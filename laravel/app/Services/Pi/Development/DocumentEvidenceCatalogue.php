<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/**
 * Cross-format, read-only candidate evidence catalogue. PDF records are complete native text lines when requested;
 * legacy marker inventories remain supported, but are not full transcription. Office records are raw
 * supported parts. No inference, admission, formula evaluation or DB writes.
 */
final class DocumentEvidenceCatalogue
{
    private const MAX_RECORDS=25000;
    private const MAX_TEXT_BYTES=24000000;

    public function read(string $id,string $path,string $sha,?int $expectedPages=null,bool $includeFootnotes=false):array
    {
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if($format==='txt')return $this->readPlainText($id,$path,$sha);
        $inventory=match($format){
            'pdf'=>(new FullDocumentInventory)->read($path,strtoupper($sha),$expectedPages??0,null,false,null,true),
            'docx','xlsx'=>(new OfficeDocumentEvidence)->read($path,$sha,$includeFootnotes),
            'csv','tsv'=>$this->readDelimited($path,$sha,$format),
            'json','xml','html','htm'=>(new StructuredDocumentEvidence)->read($path,$sha,$format),
            default=>throw new RuntimeException('PI_DOC_CATALOGUE_FORMAT_HOLD')
        };
        return $this->fromInventory($id,$inventory);
    }


    /** Explicit selected-table view, never a substitute for complete lexical DOM.
     * Reuse the qualified structured table acquisition, preserving scope and holds. */
    public function readHtmlTables(string $id,string $path,string $sha):array
    {
        $sha=strtoupper($sha);
        if(!in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),['html','htm'],true)
            ||is_link($path)||!is_file($path)||!is_readable($path))
            throw new RuntimeException('PI_DOC_CATALOGUE_HTML_TABLE_SOURCE_HOLD');
        $r=(new UniversalStructuredAcquisition)->acquire($id,$path,$sha,true);
        if(($r['state']??null)!=='CANDIDATE_ONLY'||($r['selected_method']??null)!=='HTML_TABLE_DOM'
            ||($r['coverage']??null)!=='SELECTED_SUPPORTED_DOM_TABLES_ONLY'
            ||($r['source_sha256']??null)!==$sha||($r['numeric_admission']??null)!==0
            ||($r['production_admission']??null)!=='DENIED'||!is_array($r['table_holds']??null)
            ||!is_array($r['records']??null)||!array_is_list($r['records'])||!count($r['records'])
            ||count($r['records'])>self::MAX_RECORDS)
            throw new RuntimeException('PI_DOC_CATALOGUE_HTML_TABLE_SCOPE_HOLD');
        $total=0;
        foreach($r['records'] as $record){
            if(!is_string($record['text']??null)||($total+=strlen($record['text']))>self::MAX_TEXT_BYTES
                ||!in_array($record['kind']??null,['cell','header_cell'],true)
                ||($record['metadata']['layout_scope']??null)!=='PARSED_DOM_GRID_ONLY'
                ||($record['metadata']['value_propagation']??null)!=='NOT_PERFORMED')
                throw new RuntimeException('PI_DOC_CATALOGUE_HTML_TABLE_RECORD_HOLD');
        }
        $c=['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','document_id'=>$id,'format'=>'html',
            'source_sha256'=>$sha,'fragment_count'=>count($r['records']),
            'coverage'=>['scope'=>'SELECTED_SUPPORTED_DOM_TABLES_ONLY','table_holds'=>$r['table_holds'],
                'non_table_content'=>'NOT_CATALOGUED','active_content'=>'NOT_EXECUTED',
                'complete_document_scope'=>false,'table_footnote_review'=>(new HtmlTableFootnoteReview)->review($path,$sha)],
            'source_rights'=>'NOT_ASSESSED','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$r['records']];
        $this->search($c,'integrity-check',1);
        return $c;
    }

    /** Explicit local visual route; no cloud, no automatic fallback or source mutation. */
    public function readVisual(string $id,string $path,string $sha,?int $page=null,?int $documentPages=null):array
    {
        return $this->fromInventory($id,(new VisualDocumentEvidence)->read($path,$sha,$page,$documentPages));
    }

    /** Geometry is an explicit alternate view of the same pinned PDF, not a second extraction engine. */
    public function readPdfGeometry(string $id,string $path,string $sha,int $expectedPages,?int $firstPage=null,?int $lastPage=null):array
    {
        return $this->fromInventory($id,(new PdfCoordinateEvidence)->read($path,strtoupper($sha),$expectedPages,$firstPage,$lastPage));
    }

    /** Bounded local delimited-file adapter; retain raw values, blank cells and row widths. */
    private function readDelimited(string $path,string $sha,string $format):array
    {
        if(!is_file($path)||is_link($path)||!is_readable($path)
            ||!preg_match('/\A[A-Fa-f0-9]{64}\z/D',$sha)){
            throw new RuntimeException('PI_DOC_DELIMITED_SOURCE_PIN_HOLD');
        }
        $bytes=file_get_contents($path,false,null,0,8*1024*1024+1);
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>8*1024*1024
            ||!hash_equals(strtoupper($sha),strtoupper(hash('sha256',$bytes)))){
            throw new RuntimeException('PI_DOC_DELIMITED_SOURCE_PIN_HOLD');
        }
        $encoding='UTF-8';$text=$bytes;
        if(str_starts_with($bytes,"\x00\x00\xFE\xFF")||str_starts_with($bytes,"\xFF\xFE\x00\x00")){
            throw new RuntimeException('PI_DOC_DELIMITED_ENCODING_HOLD');
        }
        if(str_starts_with($bytes,"\xEF\xBB\xBF")){$text=substr($bytes,3);$encoding='UTF-8-BOM';}
        elseif(str_starts_with($bytes,"\xFF\xFE")||str_starts_with($bytes,"\xFE\xFF")){
            $encoding=str_starts_with($bytes,"\xFF\xFE")?'UTF-16LE':'UTF-16BE';
            $raw=substr($bytes,2);
            if(!function_exists('mb_check_encoding')||!mb_check_encoding($raw,$encoding)){
                throw new RuntimeException('PI_DOC_DELIMITED_ENCODING_HOLD');
            }
            $text=mb_convert_encoding($raw,'UTF-8',$encoding);
            if(mb_convert_encoding($text,$encoding,'UTF-8')!==$raw){
                throw new RuntimeException('PI_DOC_DELIMITED_ENCODING_HOLD');
            }
        }
        if($text===''||str_contains($text,"\0")||!preg_match('//u',$text)){
            throw new RuntimeException('PI_DOC_DELIMITED_ENCODING_HOLD');
        }
        $delimiter=$format==='tsv'?"\t":',';
        $sep=preg_quote($delimiter,'~');
        // fgetcsv accepts some malformed quoting; validate each consumed raw record
        // against a strict grammar before admitting even candidate fragments.
        $field='(?:"(?:[^"]++|"")*+"|[^"'.$sep.'\r\n]*+)';
        $grammar='~\A'.$field.'(?:'.$sep.$field.')*+(?:\r\n|\n)?\z~D';
        $stream=fopen('php://temp/maxmemory:2097152','w+b');
        if($stream===false){throw new RuntimeException('PI_DOC_DELIMITED_STREAM_HOLD');}
        $fragments=[];$widths=[];$hashes=[];
        try{
            if(fwrite($stream,$text)!==strlen($text)||!rewind($stream)){
                throw new RuntimeException('PI_DOC_DELIMITED_STREAM_HOLD');
            }
            while(!feof($stream)){
                $start=ftell($stream);
                $row=fgetcsv($stream,0,$delimiter,'"','');
                $end=ftell($stream);
                if($row===false){
                    if(feof($stream)&&$start===$end){break;}
                    throw new RuntimeException('PI_DOC_DELIMITED_PARSE_HOLD');
                }
                if(!is_int($start)||!is_int($end)||$end<=$start||$end-$start>1_000_000){
                    throw new RuntimeException('PI_DOC_DELIMITED_RECORD_LIMIT_HOLD');
                }
                $raw=substr($text,$start,$end-$start);
                if(preg_match($grammar,$raw)!==1||count($row)>1024){
                    throw new RuntimeException('PI_DOC_DELIMITED_RECORD_HOLD');
                }
                $n=count($widths)+1;$widths[]=count($row);
                $hashes[]=strtoupper(hash('sha256',$raw));
                foreach($row as $i=>$value){
                    $value=$value??'';
                    if(!is_string($value)||strlen($value)>65536||count($fragments)>=self::MAX_RECORDS){
                        throw new RuntimeException('PI_DOC_DELIMITED_FRAGMENT_HOLD');
                    }
                    $fragments[]=['locator'=>$format.'#row='.$n.'/column='.($i+1),
                        'kind'=>'delimited_cell','text'=>$value,'text_sha256'=>strtoupper(hash('sha256',$value)),
                        'row'=>$n,'column'=>$i+1,'blank'=>$value==='','record_utf8_sha256'=>$hashes[$n-1]];
                }
            }
        }finally{fclose($stream);}
        if(!$widths){throw new RuntimeException('PI_DOC_DELIMITED_RECORD_HOLD');}
        return ['schema'=>'PI_DELIMITED_EVIDENCE_INVENTORY_V1','format'=>$format,
            'source_sha256'=>strtoupper($sha),'encoding'=>$encoding,'row_widths'=>$widths,
            'record_utf8_hashes'=>$hashes,'fragment_count'=>count($fragments),'fragments'=>$fragments,
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function readPlainText(string $id,string $path,string $sha):array
    {
        $sha=strtoupper($sha);
        if(!is_file($path)||is_link($path)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha))throw new RuntimeException('PI_TXT_SOURCE_HOLD');
        $raw=file_get_contents($path,false,null,0,8388609);
        if(!is_string($raw)||strlen($raw)>8388608||strtoupper(hash('sha256',$raw))!==$sha)throw new RuntimeException('PI_TXT_SOURCE_HOLD');
        $text=str_starts_with($raw,"\xEF\xBB\xBF")?substr($raw,3):$raw;
        if($text===''||!preg_match('//u',$text)||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$text))throw new RuntimeException('PI_TXT_ENCODING_HOLD');
        $lines=preg_split('/\r\n|\n|\r/',$text);
        return $this->fromInventory($id,['schema'=>'PI_TXT_INVENTORY_V1','source_sha256'=>$sha,'numeric_admission'=>0,'production_admission'=>'DENIED','lines'=>$lines]);
    }

    public function fromInventory(string $id,array $inventory):array
    {
        $sha=$inventory['source_sha256']??null;
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/D',$id)
            ||!is_string($sha)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
            ||($inventory['numeric_admission']??null)!==0
            ||($inventory['production_admission']??null)!=='DENIED'){
            throw new RuntimeException('PI_DOC_CATALOGUE_CONTRACT_HOLD');
        }
        $schema=$inventory['schema']??null;
        $records=[];$seen=[];$totalBytes=0;
        $add=static function(string $locator,string $text,string $kind,array $metadata)use(&$records,&$seen,&$totalBytes,$id,$sha):void{
            if(isset($seen[$locator])||strlen($locator)>512||strlen($text)>65536||!preg_match('//u',$text)
                ||count($records)>=self::MAX_RECORDS||($totalBytes+=strlen($text))>self::MAX_TEXT_BYTES){
                throw new RuntimeException('PI_DOC_CATALOGUE_FRAGMENT_HOLD');
            }
            $seen[$locator]=true;
            $records[]=[
                'evidence_id'=>strtoupper(hash('sha256',$sha."\0".$locator)),
                'document_id'=>$id,'source_sha256'=>$sha,'locator'=>$locator,
                'kind'=>$kind,'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),
                'status'=>'EXTRACTED_CANDIDATE','metadata'=>$metadata,
            ];
        };
        if($schema==='PI_TXT_INVENTORY_V1'){
            $format='txt';$lines=$inventory['lines']??null;
            if(!is_array($lines)||!array_is_list($lines)||!count($lines)||count($lines)>self::MAX_RECORDS)throw new RuntimeException('PI_TXT_LINES_HOLD');
            foreach($lines as $i=>$line){
                if(!is_string($line))throw new RuntimeException('PI_TXT_LINE_HOLD');
                $add('txt#line='.($i+1),$line,'plain_text_line',['line'=>$i+1]);
            }
            $coverage=['scope'=>'ALL_UTF8_TEXT_LINES','line_count'=>count($lines),'structure_semantics'=>'NOT_INFERRED'];
        }elseif($schema==='PI_RDI_01A_PAGE_INVENTORY_V2'){
            $format='pdf';$pages=$inventory['pages']??null;
            if(!is_array($pages)||count($pages)!==($inventory['expected_pages']??null)
                ||count($pages)!==($inventory['inventoried_pages']??null)||!count($pages)){
                throw new RuntimeException('PI_DOC_CATALOGUE_PAGE_DENOMINATOR_HOLD');
            }
            $pageHolds=0;
            $full=($inventory['line_scope']??null)==='ALL_NATIVE_TEXT_LINES';
            $lineCount=0;
            foreach($pages as $i=>$page){
                if(($page['pdf_page']??null)!==$i+1||!is_array($page['markers']??null)){
                    throw new RuntimeException('PI_DOC_CATALOGUE_PAGE_ID_HOLD');
                }
                $pageReview=($page['native_text_quality']['state']??null)!=='UNVERIFIED_TEXT_AVAILABLE';
                if($full){
                    if(!is_array($page['lines']??null)||!array_is_list($page['lines'])||!count($page['lines'])){
                        throw new RuntimeException('PI_DOC_CATALOGUE_LINE_DENOMINATOR_HOLD');
                    }
                    $markers=[];
                    foreach($page['markers'] as $marker){
                        $line=$marker['line']??null;
                        if(!is_int($line)||$line<1||$line>count($page['lines'])||isset($markers[$line])
                            ||!is_string($marker['kind']??null)){
                            throw new RuntimeException('PI_DOC_CATALOGUE_MARKER_HOLD');
                        }
                        $markers[$line]=$marker;
                    }
                    $encodingReviewLines=0;
                    foreach($page['lines'] as $j=>$line){
                        $n=$j+1;$text=$line['text']??null;
                        if(($line['line']??null)!==$n||!is_string($text)
                            ||strtoupper(hash('sha256',$text))!==($line['line_sha256']??null)
                            ||(isset($markers[$n])&&($markers[$n]['line_sha256']??null)!==$line['line_sha256'])){
                            throw new RuntimeException('PI_DOC_CATALOGUE_LINE_INTEGRITY_HOLD');
                        }
                        $encodingSignals=PdfCoordinateEvidence::encodingSignals($text);
                        if($encodingSignals){$encodingReviewLines++;$pageReview=true;}
                        $add('pdf#page='.($i+1).'/line='.$n,$text,'pdf_native_text_line',[
                            'original_line_sha256'=>$line['line_sha256'],
                            'marker_kind'=>$markers[$n]['kind']??null,
                            'page_quality'=>$page['native_text_quality']['state']??'UNKNOWN',
                        ]+($encodingSignals?['encoding_review_signals'=>$encodingSignals]:[]));
                        $lineCount++;
                    }
                    if(isset($page['native_text_quality']['encoding_review_lines'])
                        &&$page['native_text_quality']['encoding_review_lines']!==$encodingReviewLines)
                        throw new RuntimeException('PI_DOC_CATALOGUE_ENCODING_SCOPE_HOLD');
                }else{
                if(($page['native_text_quality']['encoding_review_lines']??0)>0)$pageReview=true;
                foreach($page['markers'] as $marker){
                    $line=$marker['line']??null;$lineHash=$marker['line_sha256']??null;
                    if(!is_int($line)||$line<1||!is_string($lineHash)||!preg_match('/\A[A-F0-9]{64}\z/D',$lineHash)
                        ||!is_string($marker['excerpt']??null)||!is_string($marker['kind']??null)){
                        throw new RuntimeException('PI_DOC_CATALOGUE_MARKER_HOLD');
                    }
                    $add('pdf#page='.($i+1).'/line='.$line,$marker['excerpt'],'pdf_marker_excerpt',[
                        'original_line_sha256'=>$lineHash,'marker_kind'=>$marker['kind'],
                        'page_quality'=>$page['native_text_quality']['state']??'UNKNOWN',
                    ]);
                }
                }
                if($pageReview)$pageHolds++;
            }
            if($full&&$lineCount!==($inventory['line_count']??null)){
                throw new RuntimeException('PI_DOC_CATALOGUE_LINE_DENOMINATOR_HOLD');
            }
            $coverage=['physical_pages'=>count($pages),'pages_requiring_visual_review'=>$pageHolds,
                'scope'=>$full?'ALL_NATIVE_TEXT_LINES':'MARKER_EXCERPTS_ONLY'];
            if($full){$coverage['native_line_count']=$lineCount;$coverage['omitted_native_lines']=0;}
        }elseif($schema==='PI_OFFICE_EVIDENCE_INVENTORY_V1'){
            $format=$inventory['format']??null;$fragments=$inventory['fragments']??null;
            if(!in_array($format,['docx','xlsx'],true)||!is_array($fragments)||count($fragments)!==($inventory['fragment_count']??null)){
                throw new RuntimeException('PI_DOC_CATALOGUE_OFFICE_CONTRACT_HOLD');
            }
            foreach($fragments as $fragment){
                $text=$fragment['text']??null;$locator=$fragment['locator']??null;$kind=$fragment['kind']??null;
                if(!is_string($text)||!is_string($locator)||!is_string($kind)||!$locator
                    ||strtoupper(hash('sha256',$text))!==($fragment['text_sha256']??null)
                    ||($format==='docx'&&!in_array($kind,['paragraph','table_cell'],true))
                    ||($format==='xlsx'&&$kind!=='worksheet_cell')){
                    throw new RuntimeException('PI_DOC_CATALOGUE_OFFICE_FRAGMENT_HOLD');
                }
                $metadata=$fragment;unset($metadata['text'],$metadata['text_sha256'],$metadata['locator'],$metadata['kind']);
                $add($locator,$text,$kind,$metadata);
            }
            $coverage=['scope'=>'SUPPORTED_PARTS_ONLY','limitations'=>$inventory['limitations']??[],
                'sheets'=>$format==='xlsx'?($inventory['sheets']??[]):[]];
            if($format==='docx'&&isset($inventory['footnote_review'])){
                $review=$inventory['footnote_review'];$refs=[];
                foreach($records as $r)foreach($r['metadata']['footnote_reference_ids']??[] as $noteId){
                    if(!is_string($noteId)||!preg_match('/\A[1-9]\d{0,8}\z/D',$noteId))
                        throw new RuntimeException('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
                    $refs[$noteId][]=$r['locator'];
                }
                if(!is_array($review)||!in_array($review['state']??null,['NO_EXPLICIT_REFERENCES','FOOTNOTE_PART_OR_RELATION_MISSING_HOLD','FOOTNOTE_REFERENCE_REVIEW_REQUIRED'],true)
                    ||($review['numeric_admission']??null)!==0||($review['production_admission']??null)!=='DENIED'
                    ||!is_array($review['notes']??null)||!array_is_list($review['notes'])||count($review['notes'])!==count($refs))
                    throw new RuntimeException('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
                $seenNotes=[];
                foreach($review['notes'] as $note){
                    $nid=$note['id']??null;
                    if(!is_string($nid)||!isset($refs[$nid])||isset($seenNotes[$nid])
                        ||($note['reference_locators']??null)!==$refs[$nid])
                        throw new RuntimeException('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
                    $seenNotes[$nid]=true;
                    if(($note['state']??null)==='EXPLICIT_REFERENCE_CANDIDATE_REVIEW_REQUIRED'){
                        if(($note['locator']??null)!=='word/footnotes.xml#footnote='.$nid
                            ||!is_string($note['text']??null)||strlen($note['text'])>65536
                            ||strtoupper(hash('sha256',$note['text']))!==($note['text_sha256']??null)
                            ||($note['semantic_scope']??null)!=='NOT_ESTABLISHED')
                            throw new RuntimeException('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
                    }elseif(($note['state']??null)!=='UNRESOLVED_REFERENCE'||isset($note['text'])||isset($note['locator']))
                        throw new RuntimeException('PI_DOC_CATALOGUE_FOOTNOTE_HOLD');
                }
                $coverage['footnote_review']=$review;
            }

        }elseif($schema==='PI_DELIMITED_EVIDENCE_INVENTORY_V1'){
            $format=$inventory['format']??null;$widths=$inventory['row_widths']??null;
            $hashes=$inventory['record_utf8_hashes']??null;$fragments=$inventory['fragments']??null;
            $encoding=$inventory['encoding']??null;
            if(!in_array($format,['csv','tsv'],true)||!in_array($encoding,['UTF-8','UTF-8-BOM','UTF-16LE','UTF-16BE'],true)
                ||!is_array($widths)||!array_is_list($widths)||!count($widths)||count($widths)>self::MAX_RECORDS
                ||!is_array($hashes)||!array_is_list($hashes)||count($hashes)!==count($widths)
                ||!is_array($fragments)||!array_is_list($fragments)||count($fragments)>self::MAX_RECORDS
                ||count($fragments)!==($inventory['fragment_count']??null)){
                throw new RuntimeException('PI_DOC_CATALOGUE_DELIMITED_CONTRACT_HOLD');
            }
            $offset=0;
            foreach($widths as $r=>$width){
                $recordHash=$hashes[$r];
                if(!is_int($width)||$width<1||$width>1024||!is_string($recordHash)
                    ||!preg_match('/\A[A-F0-9]{64}\z/D',$recordHash)){
                    throw new RuntimeException('PI_DOC_CATALOGUE_DELIMITED_ROW_HOLD');
                }
                for($c=1;$c<=$width;$c++){
                    $fragment=$fragments[$offset++]??[];$text=$fragment['text']??null;
                    $locator=$format.'#row='.($r+1).'/column='.$c;
                    if(!is_string($text)||($fragment['locator']??null)!==$locator
                        ||($fragment['kind']??null)!=='delimited_cell'||($fragment['row']??null)!==$r+1
                        ||($fragment['column']??null)!==$c||($fragment['blank']??null)!==($text==='')
                        ||($fragment['record_utf8_sha256']??null)!==$recordHash
                        ||($fragment['text_sha256']??null)!==strtoupper(hash('sha256',$text))){
                        throw new RuntimeException('PI_DOC_CATALOGUE_DELIMITED_FRAGMENT_HOLD');
                    }
                    $add($locator,$text,'delimited_cell',['row'=>$r+1,'column'=>$c,
                        'blank'=>$text==='','record_utf8_sha256'=>$recordHash]);
                }
            }
            if($offset!==count($fragments)){throw new RuntimeException('PI_DOC_CATALOGUE_DELIMITED_DENOMINATOR_HOLD');}
            $coverage=['scope'=>'ALL_PARSED_DELIMITED_CELLS','encoding'=>$encoding,'logical_rows'=>count($widths),
                'row_widths'=>$widths,'cell_count'=>$offset,'omitted_parsed_cells'=>0,
                'ragged_rows'=>count(array_unique($widths))>1,'delimiter'=>$format==='tsv'?"\t":',',
                'semantic_types'=>'NOT_INFERRED','formulas'=>'NOT_EXECUTED'];
        }elseif($schema==='PI_STRUCTURED_EVIDENCE_INVENTORY_V1'){
            $format=$inventory['format']??null;$fragments=$inventory['fragments']??null;
            $scope=$inventory['scope']??null;$encoding=$inventory['encoding']??null;
            $jsonKinds=['json_string','json_boolean','json_null','json_punctuation','json_number'];
            $domKinds=['dom_element','dom_text','dom_cdata','dom_processing_instruction','dom_comment','dom_doctype','dom_attribute'];
            if(!in_array($format,['json','xml','html'],true)||!in_array($encoding,['UTF-8','UTF-8-BOM'],true)
                ||$scope!==($format==='json'?'ALL_JSON_LEXICAL_TOKENS':'PARSED_DOM_NODES_AND_ATTRIBUTES')
                ||!is_array($fragments)||!array_is_list($fragments)||!count($fragments)||count($fragments)>self::MAX_RECORDS
                ||count($fragments)!==($inventory['fragment_count']??null)){
                throw new RuntimeException('PI_DOC_CATALOGUE_STRUCTURED_CONTRACT_HOLD');
            }
            $previousEnd=$encoding==='UTF-8-BOM'?3:0;
            foreach($fragments as $index=>$fragment){
                $locator=$fragment['locator']??null;$kind=$fragment['kind']??null;
                $text=$fragment['text']??null;$metadata=$fragment['metadata']??null;
                if(!is_string($locator)||!is_string($text)||!is_array($metadata)
                    ||!in_array($kind,$format==='json'?$jsonKinds:$domKinds,true)
                    ||($fragment['text_sha256']??null)!==strtoupper(hash('sha256',$text))){
                    throw new RuntimeException('PI_DOC_CATALOGUE_STRUCTURED_FRAGMENT_HOLD');
                }
                if($format==='json'){
                    $at=$metadata['byte_offset']??null;$size=$metadata['byte_length']??null;
                    if(!is_int($at)||!is_int($size)||$at<$previousEnd||$size<1||$size>2_000_000||$at+$size>2_000_000
                        ||$locator!=='json#byte='.$at||($metadata['token_index']??null)!==$index+1
                        ||!is_string($metadata['raw_token_sha256']??null)
                        ||!preg_match('/\A[A-F0-9]{64}\z/D',$metadata['raw_token_sha256'])){
                        throw new RuntimeException('PI_DOC_CATALOGUE_JSON_LOCATOR_HOLD');
                    }
                    $previousEnd=$at+$size;
                }elseif(!preg_match('~\A'.preg_quote($format,'~').'#node=[1-9]\d*(?:/node=[1-9]\d*)*(?:/attribute=[1-9]\d*)?\z~D',$locator)
                    ||($metadata['normalized_dom']??null)!==true||!is_string($metadata['node_name']??null)){
                    throw new RuntimeException('PI_DOC_CATALOGUE_DOM_LOCATOR_HOLD');
                }
                $add($locator,$text,$kind,$metadata);
            }
            $coverage=['scope'=>$scope,'encoding'=>$encoding,'fragment_count'=>count($fragments),
                'structure_semantics'=>'NOT_INFERRED','source_byte_equivalence'=>'NOT_ASSERTED','active_content'=>'NOT_EXECUTED'];
        }elseif($schema==='PI_PDF_COORDINATE_V1'){
            $format='pdf';$pages=$inventory['pages']??null;
            if(($inventory['state']??null)!=='CANDIDATE_ONLY'||!is_array($pages)||!array_is_list($pages)
                ||!count($pages)||count($pages)>10000||count($pages)!==($inventory['physical_pages']??null)
                ||!is_int($inventory['word_count']??null)||$inventory['word_count']>self::MAX_RECORDS
                ||($inventory['rotation_correction']??null)!=='NOT_PERFORMED'
                ||($inventory['grid_detection']??null)!=='NOT_PERFORMED'){
                throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_CONTRACT_HOLD');
            }
            $first=$inventory['first_page']??1;$last=$inventory['last_page']??count($pages);
            $documentPages=$inventory['document_physical_pages']??count($pages);
            if(!is_int($first)||!is_int($last)||!is_int($documentPages)||$first<1
                ||$last!==$first+count($pages)-1||$last>$documentPages||$documentPages>10000){
                throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_RANGE_HOLD');
            }
            $pageCoverage=[];$empty=0;$overlapPages=0;$encodingPages=0;$wordCount=0;
            $validNumber=static fn($n):bool=>(is_int($n)||is_float($n))&&is_finite((float)$n);
            foreach($pages as $i=>$page){
                $n=$first+$i;$width=$page['width']??null;$height=$page['height']??null;
                $words=$page['words']??null;$lines=$page['lines']??null;
                if(($page['page']??null)!==$n||!$validNumber($width)||!$validNumber($height)
                    ||$width<=0||$height<=0||$width>20000||$height>20000
                    ||($page['orientation']??null)!==($width>$height?'LANDSCAPE':'PORTRAIT_OR_SQUARE')
                    ||!is_array($words)||!array_is_list($words)||!is_array($lines)||!array_is_list($lines)
                    ||count($words)>self::MAX_RECORDS){
                    throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_PAGE_HOLD');
                }
                $lineById=[];$lastLine=0;$orderedIds=[];
                foreach($lines as $line){
                    $num=$line['line']??null;$ids=$line['word_ids']??null;
                    if(!is_int($num)||$num<=$lastLine||!is_array($ids)||!array_is_list($ids)||!count($ids)
                        ||count($ids)>count($words)){throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_LINE_HOLD');}
                    $lastLine=$num;
                    foreach($ids as $wordId){
                        if(!is_string($wordId)||!preg_match('/\A[A-F0-9]{64}\z/D',$wordId)
                            ||isset($lineById[$wordId])||count($orderedIds)>=count($words)){
                            throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_LINE_HOLD');
                        }
                        $lineById[$wordId]=$num;$orderedIds[]=$wordId;
                    }
                }
                if(count($orderedIds)!==count($words)){throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_DENOMINATOR_HOLD');}
                foreach($words as $j=>$word){
                    $loc='pdf#page='.$n.'/word='.($j+1);$wordId=strtoupper(hash('sha256',$sha."\0".$loc));
                    $text=$word['text']??null;$box=$word['box']??null;
                    if(($word['locator']??null)!==$loc||($word['evidence_id']??null)!==$wordId
                        ||($orderedIds[$j]??null)!==$wordId||!is_string($text)||$text===''
                        ||($word['text_sha256']??null)!==strtoupper(hash('sha256',$text))
                        ||!is_array($box)||!array_is_list($box)||count($box)!==4){
                        throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_WORD_HOLD');
                    }
                    foreach($box as $v){if(!$validNumber($v)){throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_BOX_HOLD');}}
                    if($box[0]<-1||$box[1]<-1||$box[2]>$width+1||$box[3]>$height+1||$box[2]<=$box[0]||$box[3]<=$box[1]){
                        throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_BOX_HOLD');
                    }
                    $add($loc,$text,'pdf_native_word_geometry',['page'=>$n,'line'=>$lineById[$wordId],
                        'box'=>$box,'coordinate_space'=>'POPPLER_NATIVE_POINTS','confidence'=>'NOT_ASSESSED']);
                    $wordCount++;
                }
                $flags=PdfCoordinateEvidence::reviewFlags($words);
                foreach($flags as $key=>$value){
                    // Legacy inventory with no new flags remains replayable only
                    // if recomputation finds zero new issues.
                    $actual=$page[$key]??(in_array($key,['conflicting_colocated_word_count','replacement_character_word_count'],true)?0:null);
                    if($actual!==$value)throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_PAGE_STATE_HOLD');
                }
                if(!$words)$empty++;
                if($flags['state']==='OVERLAP_REVIEW_REQUIRED')$overlapPages++;
                if($flags['replacement_character_word_count']>0)$encodingPages++;
                $pageCoverage[]=['page'=>$n,'width'=>$width,'height'=>$height,'orientation'=>$page['orientation'],
                    'word_count'=>count($words)]+$flags;
            }
            if($wordCount!==$inventory['word_count']){throw new RuntimeException('PI_DOC_CATALOGUE_GEOMETRY_DENOMINATOR_HOLD');}
            $coverage=['scope'=>'NATIVE_WORD_GEOMETRY_ONLY','physical_pages'=>count($pages),'word_count'=>$wordCount,
                'first_page'=>$first,'last_page'=>$last,'document_physical_pages'=>$documentPages,
                'complete_document_scope'=>$first===1&&$last===$documentPages,
                'pages_without_words'=>$empty,'overlap_review_pages'=>$overlapPages,'encoding_review_pages'=>$encodingPages,'pages'=>$pageCoverage,
                'table_reconstruction'=>'NOT_PERFORMED','ocr'=>'NOT_PERFORMED'];
        }elseif($schema==='PI_VISUAL_EVIDENCE_INVENTORY_V1'){
            $format=$inventory['format']??null;$page=$inventory['page']??null;$docPages=$inventory['document_physical_pages']??null;
            $width=$inventory['width']??null;$height=$inventory['height']??null;$raster=$inventory['raster_sha256']??null;
            $fragments=$inventory['fragments']??null;
            if(!in_array($format,['pdf','image'],true)||!is_int($page)||!is_int($docPages)||$page<1||$page>$docPages||$docPages>10000
                ||($format==='image'&&($page!==1||$docPages!==1))||!is_int($width)||!is_int($height)
                ||$width<1||$height<1||$width>8000||$height>8000||$width*$height>20_000_000
                ||!is_string($raster)||!preg_match('/\A[A-F0-9]{64}\z/D',$raster)
                ||!is_array($fragments)||!array_is_list($fragments)||count($fragments)>self::MAX_RECORDS
                ||count($fragments)!==($inventory['fragment_count']??null)
                ||($inventory['state']??null)!==($fragments?'OCR_CANDIDATE_ONLY':'OCR_NO_WORDS_REVIEW_REQUIRED')){
                throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_CONTRACT_HOLD');
            }
            $view=$inventory['ocr_view']??'STANDARD';
            $ocrSha=$inventory['ocr_input_raster_sha256']??$raster;
            if(!is_string($ocrSha)||!preg_match('/\A[A-F0-9]{64}\z/D',$ocrSha)||($view==='STANDARD'&&$ocrSha!==$raster))
                throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_INPUT_PIN_HOLD');
            if(!in_array($view,['STANDARD','RASTER_GRID'],true))throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_VIEW_HOLD');
            $lastRow=1;
            foreach($fragments as $i=>$f){
                $loc=$format.'#page='.$page.($view==='RASTER_GRID'?'/ocr-grid-word=':'/ocr-word=').($i+1);$value=$f['text']??null;$m=$f['metadata']??null;
                $box=$m['box']??null;$conf=$m['ocr_confidence_raw']??null;$row=$m['tsv_row']??null;
                if(($f['locator']??null)!==$loc||($f['kind']??null)!=='ocr_word_candidate'||!is_string($value)||$value===''
                    ||($f['text_sha256']??null)!==strtoupper(hash('sha256',$value))||!is_array($m)
                    ||($m['page']??null)!==$page||($m['word']??null)!==$i+1||($m['raster_sha256']??null)!==$raster||($m['ocr_input_raster_sha256']??$raster)!==$ocrSha
                    ||($m['coordinate_space']??null)!=='RASTER_PIXELS'||!is_string($conf)
                    ||!preg_match('/\A\d{1,3}(?:\.\d{1,12})?\z/D',$conf)||(float)$conf>100
                    ||!is_int($row)||$row<=$lastRow||!is_string($m['tsv_row_sha256']??null)
                    ||!preg_match('/\A[A-F0-9]{64}\z/D',$m['tsv_row_sha256'])
                    ||!is_array($box)||!array_is_list($box)||count($box)!==4){
                    throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_WORD_HOLD');
                }
                foreach($box as $v){if(!is_int($v)){throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_BOX_HOLD');}}
                if($box[0]<0||$box[1]<0||$box[2]<=$box[0]||$box[3]<=$box[1]||$box[2]>$width||$box[3]>$height){
                    throw new RuntimeException('PI_DOC_CATALOGUE_VISUAL_BOX_HOLD');
                }
                $lastRow=$row;$add($loc,$value,'ocr_word_candidate',$m);
            }
            $coverage=['scope'=>'SINGLE_RASTER_OCR_CANDIDATES','ocr_view'=>$view,'ocr_input_raster_sha256'=>$ocrSha,'page'=>$page,'document_physical_pages'=>$docPages,
                'raster_sha256'=>$raster,'width'=>$width,'height'=>$height,'word_count'=>count($fragments),
                'state'=>$inventory['state'],'engine_version'=>$inventory['engine_version']??null,
                'language'=>$inventory['language']??null,'language_model_pin'=>$inventory['language_model_pin']??'NOT_VERIFIED',
                'rotation_correction'=>$inventory['rotation_correction']??'NOT_PERFORMED','page_segmentation_mode'=>$inventory['page_segmentation_mode']??null,'table_reconstruction'=>'NOT_PERFORMED',
                'ocr_accuracy'=>'NOT_ASSESSED','coordinate_space'=>'RASTER_PIXELS'];
        }else{throw new RuntimeException('PI_DOC_CATALOGUE_SCHEMA_HOLD');}
        return [
            'schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','document_id'=>$id,'format'=>$format,
            'source_sha256'=>$sha,'fragment_count'=>count($records),'coverage'=>$coverage,
            'source_rights'=>'NOT_ASSESSED','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records,
        ];
    }

    /** Literal AND search, stable order; no semantic relevance or legal judgment. */
    /** Native window uses the existing lexical inventory but binds its page
     * locators to the original physical PDF, never a synthetic split PDF. */
    public function nativeWindow(string $id,string $sha,int $physicalPages,int $first,int $last,string $text):array
    {
        if($physicalPages<1||$physicalPages>10000||$first<1||$last<$first||$last>$physicalPages||$last-$first+1>20)
            throw new RuntimeException('PI_DOC_NATIVE_WINDOW_SCOPE_HOLD');
        $i=(new FullDocumentInventory)->inventory($text,$last-$first+1,true)+['source_sha256'=>$sha];
        $c=$this->fromInventory($id,$i);
        foreach($c['records'] as &$r){
            if(!preg_match('~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$r['locator'],$m))
                throw new RuntimeException('PI_DOC_NATIVE_WINDOW_LOCATOR_HOLD');
            $r['locator']='pdf#page='.($first+(int)$m[1]-1).'/line='.$m[2];
            $r['evidence_id']=strtoupper(hash('sha256',$sha."\0".$r['locator']));
            // Zone/heading signals within a window are local observations only.
            $r['metadata']['native_window_scope']='WINDOW_LOCAL_NO_CROSS_PAGE_INFERENCE';
        }unset($r);
        $c['coverage']['scope']='NATIVE_PHYSICAL_PAGE_WINDOW';
        $c['coverage']['source_physical_pages']=$physicalPages;
        $c['coverage']['sample_pages']=[$first,$last];
        $c['coverage']['complete_document_scope']=false;
        $this->verifyNativeWindow($c,$id,$sha,$physicalPages,$first,$last);
        return $c;
    }

    public function verifyNativeWindow(array $c,string $id,string $sha,int $physicalPages,int $first,int $last):void
    {
        $this->search($c,'integrity-check',1);
        $v=$c['coverage']??[];
        if($first<1||$last<$first||$last>$physicalPages||$physicalPages>10000||$last-$first+1>20
            ||($c['document_id']??null)!==$id||($c['source_sha256']??null)!==$sha||($c['format']??null)!=='pdf'
            ||($v['scope']??null)!=='NATIVE_PHYSICAL_PAGE_WINDOW'||($v['physical_pages']??null)!==$last-$first+1
            ||($v['source_physical_pages']??null)!==$physicalPages||($v['sample_pages']??null)!==[$first,$last]
            ||($v['complete_document_scope']??null)!==false||($v['native_line_count']??null)!==$c['fragment_count']
            ||($v['omitted_native_lines']??null)!==0)
            throw new RuntimeException('PI_DOC_NATIVE_WINDOW_SCOPE_HOLD');
        $counts=[];$previous=$first;
        foreach($c['records'] as $r){
            if(($r['kind']??null)!=='pdf_native_text_line'
                ||!preg_match('~\Apdf#page=([1-9]\d*)/line=([1-9]\d*)\z~D',$r['locator'],$m))
                throw new RuntimeException('PI_DOC_NATIVE_WINDOW_LOCATOR_HOLD');
            $p=(int)$m[1];$line=(int)$m[2];
            if($p<$first||$p>$last||$p<$previous||$line!==($counts[$p]??0)+1
                ||($r['metadata']['native_window_scope']??null)!=='WINDOW_LOCAL_NO_CROSS_PAGE_INFERENCE')
                throw new RuntimeException('PI_DOC_NATIVE_WINDOW_LOCATOR_HOLD');
            $counts[$p]=$line;$previous=$p;
        }
        if(array_keys($counts)!==range($first,$last))throw new RuntimeException('PI_DOC_NATIVE_WINDOW_DENOMINATOR_HOLD');
    }

    public function search(array $catalogue,string $query,int $limit=25):array
    {
        if(($catalogue['schema']??null)!=='PI_DOCUMENT_EVIDENCE_CATALOGUE_V1'
            ||($catalogue['production_admission']??null)!=='DENIED'
            ||($catalogue['numeric_admission']??null)!==0
            ||!is_array($catalogue['records']??null)||count($catalogue['records'])>self::MAX_RECORDS
            ||count($catalogue['records'])!==($catalogue['fragment_count']??null)
            ||strlen($query)>256||!preg_match('//u',$query)||$limit<1||$limit>100){
            throw new RuntimeException('PI_DOC_CATALOGUE_SEARCH_HOLD');
        }
        $terms=preg_split('/\s+/u',trim(mb_strtolower($query,'UTF-8')),-1,PREG_SPLIT_NO_EMPTY);
        if(!$terms||count($terms)>12){throw new RuntimeException('PI_DOC_CATALOGUE_QUERY_HOLD');}
        $matches=[];$count=0;$seen=[];
        foreach($catalogue['records'] as $r){
            if(!is_string($r['text']??null)||strlen($r['text'])>65536
                ||!is_string($r['locator']??null)||isset($seen[$r['locator']])
                ||($r['document_id']??null)!==($catalogue['document_id']??null)
                ||($r['source_sha256']??null)!==($catalogue['source_sha256']??null)
                ||($r['status']??null)!=='EXTRACTED_CANDIDATE'
                ||strtoupper(hash('sha256',$r['text']))!==($r['text_sha256']??null)
                ||strtoupper(hash('sha256',$r['source_sha256']."\0".$r['locator']))!==($r['evidence_id']??null)){
                throw new RuntimeException('PI_DOC_CATALOGUE_SEARCH_RECORD_HOLD');
            }
            $seen[$r['locator']]=true;
            $text=mb_strtolower($r['text'],'UTF-8');
            foreach($terms as $term){if(!str_contains($text,$term)){continue 2;}}
            $count++;if(count($matches)<$limit){$matches[]=$r;}
        }
        return ['schema'=>'PI_DOCUMENT_EVIDENCE_SEARCH_V1','match_count'=>$count,
            'returned_count'=>count($matches),'records'=>$matches,'method'=>'LITERAL_ALL_TERMS',
            'coverage'=>'CATALOGUED_FRAGMENTS_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
