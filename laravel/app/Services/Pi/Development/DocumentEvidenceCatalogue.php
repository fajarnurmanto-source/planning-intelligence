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

    public function read(string $id,string $path,string $sha,?int $expectedPages=null):array
    {
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        $inventory=match($format){
            'pdf'=>(new FullDocumentInventory)->read($path,strtoupper($sha),$expectedPages??0,null,false,null,true),
            'docx','xlsx'=>(new OfficeDocumentEvidence)->read($path,$sha),
            default=>throw new RuntimeException('PI_DOC_CATALOGUE_FORMAT_HOLD')
        };
        return $this->fromInventory($id,$inventory);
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
        if($schema==='PI_RDI_01A_PAGE_INVENTORY_V2'){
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
                if(($page['native_text_quality']['state']??null)!=='UNVERIFIED_TEXT_AVAILABLE'){$pageHolds++;}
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
                    foreach($page['lines'] as $j=>$line){
                        $n=$j+1;$text=$line['text']??null;
                        if(($line['line']??null)!==$n||!is_string($text)
                            ||strtoupper(hash('sha256',$text))!==($line['line_sha256']??null)
                            ||(isset($markers[$n])&&($markers[$n]['line_sha256']??null)!==$line['line_sha256'])){
                            throw new RuntimeException('PI_DOC_CATALOGUE_LINE_INTEGRITY_HOLD');
                        }
                        $add('pdf#page='.($i+1).'/line='.$n,$text,'pdf_native_text_line',[
                            'original_line_sha256'=>$line['line_sha256'],
                            'marker_kind'=>$markers[$n]['kind']??null,
                            'page_quality'=>$page['native_text_quality']['state']??'UNKNOWN',
                        ]);
                        $lineCount++;
                    }
                }else{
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
            $coverage=['scope'=>'SUPPORTED_PARTS_ONLY','limitations'=>$inventory['limitations']??[]];
        }else{throw new RuntimeException('PI_DOC_CATALOGUE_SCHEMA_HOLD');}
        return [
            'schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','document_id'=>$id,'format'=>$format,
            'source_sha256'=>$sha,'fragment_count'=>count($records),'coverage'=>$coverage,
            'source_rights'=>'NOT_ASSESSED','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records,
        ];
    }

    /** Literal AND search, stable order; no semantic relevance or legal judgment. */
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
