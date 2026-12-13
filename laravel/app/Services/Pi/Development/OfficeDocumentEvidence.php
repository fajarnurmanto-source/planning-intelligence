<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Local, read-only OOXML evidence inventory. No formulas executed, external
 * relationships followed, document writes or legal/numeric admission.
 * Supports standard transitional DOCX and XLSX only.
 */
final class OfficeDocumentEvidence
{
    private const W='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const S='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const R='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const P='http://schemas.openxmlformats.org/package/2006/relationships';
    private const C='http://schemas.openxmlformats.org/package/2006/content-types';
    private const LIMIT=16_000_000;
    private int $bytes=0;
    private int $count=0;
    private int $outputBytes=0;
    private array $seen=[];

    public function read(string $path, string $expectedSha,bool $includeFootnotes=false): array
    {
        $this->bytes=0; $this->count=0; $this->outputBytes=0; $this->seen=[];
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if (!in_array($format,['docx','xlsx'],true) || !is_file($path) || is_link($path)
            || !is_readable($path) || filesize($path)>80*1024*1024
            || !preg_match('/\A[A-Fa-f0-9]{64}\z/D',$expectedSha)
            || !hash_equals(strtoupper($expectedSha),strtoupper((string)hash_file('sha256',$path)))) {
            throw new RuntimeException('PI_OFFICE_SOURCE_PIN_HOLD');
        }
        $zip=new ZipArchive;
        if ($zip->open($path,ZipArchive::RDONLY)!==true) {
            throw new RuntimeException('PI_OFFICE_ZIP_HOLD');
        }
        try {
            if ($zip->numFiles>4096) { throw new RuntimeException('PI_OFFICE_PACKAGE_SIZE_HOLD'); }
            for ($i=0;$i<$zip->numFiles;$i++) {
                $name=$zip->getNameIndex($i);
                if (!is_string($name) || isset($this->seen[$name])
                    || !preg_match('~\A[A-Za-z0-9_.\[\]/ -]+\z~D',$name)
                    || preg_match('~(?:^|/)\.\.?(?:/|$)~',$name) || str_starts_with($name,'/')) {
                    throw new RuntimeException('PI_OFFICE_PACKAGE_PATH_HOLD');
                }
                $this->seen[$name]=true;
                if (preg_match('~(?:vbaProject\.bin|/embeddings/|/activeX/)~i',$name)) {
                    throw new RuntimeException('PI_OFFICE_ACTIVE_CONTENT_HOLD');
                }
            }
            $types=$this->xml($zip,'[Content_Types].xml',self::C,'Types');
            $main=$format==='docx'?'/word/document.xml':'/xl/workbook.xml';
            $expected=$format==='docx'
                ?'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'
                :'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
            $matches=$this->xp($types,'c',self::C)->query('/c:Types/c:Override');
            $found=0;
            foreach ($matches as $part) {
                if ($part->getAttribute('PartName')===$main && $part->getAttribute('ContentType')===$expected) { $found++; }
            }
            if ($found!==1) { throw new RuntimeException('PI_OFFICE_CONTENT_TYPE_HOLD'); }
            $result=$format==='docx'?$this->word($zip,$includeFootnotes):$this->sheet($zip);
        } finally { $zip->close(); }
        clearstatcache(true,$path);
        if (!hash_equals(strtoupper($expectedSha),strtoupper((string)hash_file('sha256',$path)))) {
            throw new RuntimeException('PI_OFFICE_SOURCE_DRIFT_HOLD');
        }
        return [
            'schema'=>'PI_OFFICE_EVIDENCE_INVENTORY_V1','format'=>$format,
            'source_sha256'=>strtoupper($expectedSha),'fragment_count'=>$this->count,
            'coverage'=>'SUPPORTED_PARTS_ONLY','source_rights'=>'NOT_ASSESSED',
            'semantic_verification'=>'NOT_PERFORMED','legal_harmonization'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED',
        ]+$result;
    }

    private function xml(ZipArchive $zip,string $part,string $ns,string $root): DOMDocument
    {
        $stat=$zip->statName($part);
        if (!$stat || $stat['size']<1 || $stat['size']>self::LIMIT
            || $this->bytes+$stat['size']>48_000_000) {
            throw new RuntimeException('PI_OFFICE_XML_SIZE_OR_PART_HOLD');
        }
        $raw=$zip->getFromName($part,self::LIMIT+1);
        if (!is_string($raw) || strlen($raw)!==$stat['size'] || !preg_match('//u',$raw)
            || str_contains($raw,"\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$raw)
            || preg_match('/<\?xml[^>]*encoding\s*=\s*["\'](?!UTF-8["\'])/i',$raw)) {
            throw new RuntimeException('PI_OFFICE_UNSAFE_XML_HOLD');
        }
        $this->bytes+=strlen($raw);
        $doc=new DOMDocument;
        $doc->resolveExternals=false; $doc->substituteEntities=false;
        if (!@$doc->loadXML($raw,LIBXML_NONET) || $doc->doctype!==null
            || $doc->documentElement?->namespaceURI!==$ns || $doc->documentElement?->localName!==$root) {
            throw new RuntimeException('PI_OFFICE_XML_SCHEMA_HOLD');
        }
        return $doc;
    }

    private function xp(DOMDocument $doc,string $prefix,string $ns): DOMXPath
    {
        $xp=new DOMXPath($doc); $xp->registerNamespace($prefix,$ns); return $xp;
    }

    private function text(DOMXPath $xp,string $query,DOMElement $node): string
    {
        $value='';
        foreach ($xp->query($query,$node) as $t) { $value.=$t->textContent; }
        if (strlen($value)>65536) { throw new RuntimeException('PI_OFFICE_FRAGMENT_SIZE_HOLD'); }
        return $value;
    }

    private function fragment(string $locator,string $value,array $extra=[]): array
    {
        if (++$this->count>25000 || strlen($value)>65536
            || ($this->outputBytes+=strlen($value)+strlen($extra['raw_value']??''))>24_000_000) {
            throw new RuntimeException('PI_OFFICE_FRAGMENT_LIMIT_HOLD');
        }
        return ['locator'=>$locator,'text'=>$value,'text_sha256'=>strtoupper(hash('sha256',$value))]+$extra;
    }

    private function word(ZipArchive $zip,bool $includeFootnotes=false): array
    {
        $doc=$this->xml($zip,'word/document.xml',self::W,'document');
        $xp=$this->xp($doc,'w',self::W);
        $fragments=[]; $p=0; $table=0; $unsupported=[];
        $body=$xp->query('/w:document/w:body');
        if ($body->length!==1) { throw new RuntimeException('PI_OFFICE_WORD_BODY_HOLD'); }
        foreach ($xp->query('/w:document/w:body/*') as $block) {
            if ($block->namespaceURI!==self::W) { $unsupported[]='NON_WORD_BODY_BLOCK'; continue; }
            if ($block->localName==='p') {
                $p++;
                $fragments[]=$this->fragment('word/document.xml#paragraph='.$p,$this->text($xp,'.//w:t[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$block),['kind'=>'paragraph']+($includeFootnotes?$this->footnoteRefs($xp,$block):[]));
            } elseif ($block->localName==='tbl') {
                $table++;
                $this->wordTable($xp,$block,'word/document.xml#table='.$table,$fragments,1,$includeFootnotes);
            } elseif ($block->localName!=='sectPr') { $unsupported[]='WRAPPED_BODY_BLOCK'; }
        }
        if ($xp->query('//w:tbl//w:tbl|//w:gridSpan|//w:vMerge|//w:ins|//w:del|//w:txbxContent|//w:fldSimple|//w:instrText|//w:tab|//w:br|//w:drawing|//w:pict|//w:altChunk')->length>0) {
            $unsupported[]='COMPLEX_WORD_LAYOUT_OR_FIELDS_REQUIRE_REVIEW';
        }
        $result=['fragments'=>$fragments,'limitations'=>array_values(array_unique(array_merge(
            ['MAIN_BODY_ONLY','NO_PHYSICAL_PAGE_MAPPING','NO_HEADER_FOOTNOTE_OR_VISUAL_EXTRACTION'],$unsupported)))];
        if($includeFootnotes){
            $result['footnote_review']=$this->wordFootnotes($zip,$fragments);
            $result['limitations']=array_values(array_diff($result['limitations'],['NO_HEADER_FOOTNOTE_OR_VISUAL_EXTRACTION']));
            $result['limitations'][]='NO_HEADER_OR_VISUAL_EXTRACTION_FOOTNOTES_EXPLICIT_REFERENCE_REVIEW_ONLY';
        }
        return $result;
    }


    /** Physical cells retain their stable locators; nested tables have parent-qualified paths.
     * Vertical continuation is linked only to an immediately preceding explicit restart/continuation.
     */
    private function wordTable(DOMXPath $xp,DOMElement $table,string $prefix,array &$fragments,int $depth,bool $includeFootnotes=false):void
    {
        if($depth>12||strlen($prefix)>380)throw new RuntimeException('PI_OFFICE_TABLE_DEPTH_HOLD');
        $gridWidth=$xp->query('./w:tblGrid/w:gridCol',$table)->length;
        if($gridWidth>1024)throw new RuntimeException('PI_OFFICE_TABLE_GRID_HOLD');
        $row=0;$previous=[];
        foreach($xp->query('./w:tr',$table) as $tr){
            if(++$row>25000)throw new RuntimeException('PI_OFFICE_TABLE_ROW_HOLD');
            $before=$xp->query('./w:trPr/w:gridBefore',$tr);
            $after=$xp->query('./w:trPr/w:gridAfter',$tr);
            $offset=$this->wordGridValue($before,0,0);
            $tail=$this->wordGridValue($after,0,0);
            $column=$offset+1;$cell=0;$next=[];
            foreach($xp->query('./w:tc',$tr) as $tc){
                $cell++;
                $span=$this->wordGridValue($xp->query('./w:tcPr/w:gridSpan',$tc),1,1);
                $end=$column+$span-1;
                if($end>1024||($gridWidth&&$end>$gridWidth))throw new RuntimeException('PI_OFFICE_TABLE_GRID_HOLD');
                $locator=$prefix.'/row='.$row.'/cell='.$cell;
                $paragraphs=[];
                foreach($xp->query('./w:p',$tc) as $para){
                    $paragraphs[]=$this->text($xp,'.//w:t[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$para);
                }
                $value=implode("\n",$paragraphs);
                $merges=$xp->query('./w:tcPr/w:vMerge',$tc);
                if($merges->length>1)throw new RuntimeException('PI_OFFICE_TABLE_MERGE_HOLD');
                $merge=$merges->length?($merges->item(0)->getAttributeNS(self::W,'val')?:'continue'):'none';
                if(!in_array($merge,['none','restart','continue'],true))throw new RuntimeException('PI_OFFICE_TABLE_MERGE_HOLD');
                $range=$column.':'.$end;$anchor=null;$mergeState='NOT_MERGED';
                if($merge==='restart'){$anchor=$locator;$next[$range]=$anchor;$mergeState='EXPLICIT_RESTART';}
                elseif($merge==='continue'){
                    if(isset($previous[$range])&&$value===''&&$xp->query('./w:tbl',$tc)->length===0){
                        $anchor=$previous[$range];$next[$range]=$anchor;$mergeState='EXPLICIT_CONTINUATION_CANDIDATE';
                    }else{$mergeState='CONTINUATION_CONFLICT_HOLD';}
                }
                $fragments[]=$this->fragment($locator,$value,['kind'=>'table_cell',
                    'column_semantics'=>'EXPLICIT_GRID_POSITION_CANDIDATE','table_locator'=>$prefix,'row'=>$row,
                    'physical_cell'=>$cell,'column_start'=>$column,'column_end'=>$end,'grid_width'=>$gridWidth?:null,
                    'vertical_merge'=>$merge,'vertical_merge_state'=>$mergeState,'merge_anchor_locator'=>$anchor,
                    'nested_table_count'=>$xp->query('./w:tbl',$tc)->length,'row_grid_before'=>$offset,'row_grid_after'=>$tail]+($includeFootnotes?$this->footnoteRefs($xp,$tc):[]));
                $nested=0;
                foreach($xp->query('./w:tbl',$tc) as $child)$this->wordTable($xp,$child,$locator.'/table='.(++$nested),$fragments,$depth+1,$includeFootnotes);
                $column=$end+1;
            }
            if($column-1+$tail>1024||($gridWidth&&$column-1+$tail!==$gridWidth))
                throw new RuntimeException('PI_OFFICE_TABLE_GRID_HOLD');
            $previous=$next;
        }
    }

    /** Only references in a direct paragraph belong to this body cell.
     * Nested table references are processed at their own physical locator. */
    private function footnoteRefs(DOMXPath $xp,DOMElement $node):array
    {
        $q=$node->localName==='tc'?'./w:p//w:footnoteReference':' .//w:footnoteReference';
        $refs=[];
        foreach($xp->query(trim($q).'[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$node) as $ref){
            $raw=$ref->getAttributeNS(self::W,'id');
            if(!preg_match('/\A[1-9]\d{0,8}\z/D',$raw))throw new RuntimeException('PI_OFFICE_FOOTNOTE_ID_HOLD');
            $refs[]=$raw;
            if(count($refs)>128)throw new RuntimeException('PI_OFFICE_FOOTNOTE_LIMIT_HOLD');
        }
        return $refs?['footnote_reference_ids'=>$refs]:[];
    }

    private function wordFootnotes(ZipArchive $zip,array $fragments):array
    {
        $refs=[];
        foreach($fragments as $f)foreach($f['footnote_reference_ids']??[] as $id){
            $refs[$id][]=$f['locator'];
            if(count($refs)>1024||count($refs[$id])>128)throw new RuntimeException('PI_OFFICE_FOOTNOTE_LIMIT_HOLD');
        }
        $result=['state'=>'NO_EXPLICIT_REFERENCES','notes'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(!$refs)return $result;
        // Only the canonical internal OOXML part and explicit relationship are
        // accepted. No arbitrary ZIP path, external link or relation traversal.
        if(!$zip->statName('word/_rels/document.xml.rels')||!$zip->statName('word/footnotes.xml')){
            $result['state']='FOOTNOTE_PART_OR_RELATION_MISSING_HOLD';
            foreach($refs as $id=>$locs)$result['notes'][]=['id'=>(string)$id,'reference_locators'=>$locs,'state'=>'UNRESOLVED_REFERENCE'];
            return $result;
        }
        $rels=$this->xml($zip,'word/_rels/document.xml.rels',self::P,'Relationships');
        $rx=$this->xp($rels,'r',self::P);$hits=0;
        foreach($rx->query('/r:Relationships/r:Relationship') as $rel){
            if($rel->getAttribute('Type')!==self::R.'/footnotes')continue;
            if($rel->getAttribute('Target')!=='footnotes.xml'||$rel->getAttribute('TargetMode')!=='')
                throw new RuntimeException('PI_OFFICE_FOOTNOTE_RELATION_HOLD');
            $hits++;
        }
        if($hits!==1)throw new RuntimeException('PI_OFFICE_FOOTNOTE_RELATION_HOLD');
        $doc=$this->xml($zip,'word/footnotes.xml',self::W,'footnotes');$xp=$this->xp($doc,'w',self::W);
        $notes=[];$bytes=0;
        foreach($xp->query('/w:footnotes/w:footnote') as $n){
            $id=$n->getAttributeNS(self::W,'id');
            if(!isset($refs[$id]))continue;
            if(isset($notes[$id]))throw new RuntimeException('PI_OFFICE_FOOTNOTE_DUPLICATE_HOLD');
            $parts=[];
            foreach($xp->query('./w:p',$n) as $p)$parts[]=$this->text($xp,'.//w:t[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$p);
            $value=implode("\n",$parts);
            if(strlen($value)>65536||($bytes+=strlen($value))>2_000_000)
                throw new RuntimeException('PI_OFFICE_FOOTNOTE_LIMIT_HOLD');
            $notes[$id]=['id'=>(string)$id,'locator'=>'word/footnotes.xml#footnote='.$id,'text'=>$value,
                'text_sha256'=>strtoupper(hash('sha256',$value)),'reference_locators'=>$refs[$id],
                'state'=>'EXPLICIT_REFERENCE_CANDIDATE_REVIEW_REQUIRED',
                'semantic_scope'=>'NOT_ESTABLISHED'];
        }
        foreach($refs as $id=>$locs)$result['notes'][]=$notes[$id]??['id'=>(string)$id,'reference_locators'=>$locs,'state'=>'UNRESOLVED_REFERENCE'];
        $result['state']='FOOTNOTE_REFERENCE_REVIEW_REQUIRED';
        return $result;
    }

    private function wordGridValue(\DOMNodeList $nodes,int $default,int $minimum):int
    {
        if($nodes->length===0)return $default;
        if($nodes->length!==1)throw new RuntimeException('PI_OFFICE_TABLE_GRID_HOLD');
        $raw=$nodes->item(0)->getAttributeNS(self::W,'val');
        if(!preg_match('/\A(?:0|[1-9]\d{0,3})\z/D',$raw)||(int)$raw<$minimum||(int)$raw>1024)
            throw new RuntimeException('PI_OFFICE_TABLE_GRID_HOLD');
        return (int)$raw;
    }

    private function cellCoordinates(string $address):array
    {
        if(!preg_match('/\A([A-Z]{1,3})([1-9][0-9]{0,6})\z/D',$address,$m))
            throw new RuntimeException('PI_OFFICE_MERGE_RANGE_HOLD');
        $column=0;foreach(str_split($m[1]) as $letter)$column=$column*26+ord($letter)-64;
        if($column>16384||(int)$m[2]>1048576)throw new RuntimeException('PI_OFFICE_MERGE_RANGE_HOLD');
        return [(int)$m[2],$column];
    }

    /** Preserve declared rectangles, never duplicate values into covered coordinates. */
    private function sheetMerges(DOMXPath $xp,string $part,array $cells):array
    {
        $nodes=$xp->query('/s:worksheet/s:mergeCells/s:mergeCell');
        if($nodes->length>1024)throw new RuntimeException('PI_OFFICE_MERGE_LIMIT_HOLD');
        $out=[];$boxes=[];$byAddress=[];
        foreach($cells as $address=>$cell)$byAddress[$address]=$this->cellCoordinates($address);
        if(count($cells)*$nodes->length>2_000_000)throw new RuntimeException('PI_OFFICE_MERGE_LIMIT_HOLD');
        foreach($nodes as $node){
            $ref=$node->getAttribute('ref');$ends=explode(':',$ref);
            if(count($ends)!==2)throw new RuntimeException('PI_OFFICE_MERGE_RANGE_HOLD');
            [$r1,$c1]=$this->cellCoordinates($ends[0]);[$r2,$c2]=$this->cellCoordinates($ends[1]);
            if($r2<$r1||$c2<$c1||($r1===$r2&&$c1===$c2))throw new RuntimeException('PI_OFFICE_MERGE_RANGE_HOLD');
            foreach($boxes as $b)if(max($r1,$b[0])<=min($r2,$b[2])&&max($c1,$b[1])<=min($c2,$b[3]))
                throw new RuntimeException('PI_OFFICE_MERGE_OVERLAP_HOLD');
            $boxes[]=[$r1,$c1,$r2,$c2];$covered=[];$conflicts=[];
            foreach($byAddress as $address=>[$r,$c]){
                if($address===$ends[0]||$r<$r1||$r>$r2||$c<$c1||$c>$c2)continue;
                $covered[]=$part.'#'.$address;
                if($cells[$address]['nonempty'])$conflicts[]=$part.'#'.$address;
            }
            $anchor=isset($cells[$ends[0]])?$part.'#'.$ends[0]:null;
            $out[]=['range'=>$ref,'row_start'=>$r1,'row_end'=>$r2,'column_start'=>$c1,'column_end'=>$c2,
                'anchor_locator'=>$anchor,'explicit_covered_cell_locators'=>$covered,'conflict_locators'=>$conflicts,
                'state'=>$conflicts?'COVERED_NONEMPTY_CONFLICT_HOLD':($anchor===null?'ANCHOR_ABSENT_HOLD':'EXPLICIT_MERGE_CANDIDATE'),
                'value_propagation'=>'NOT_PERFORMED'];
        }
        return $out;
    }

    private function sheet(ZipArchive $zip): array
    {
        $book=$this->xml($zip,'xl/workbook.xml',self::S,'workbook');
        $rels=$this->xml($zip,'xl/_rels/workbook.xml.rels',self::P,'Relationships');
        $rx=$this->xp($rels,'p',self::P); $map=[];
        foreach ($rx->query('/p:Relationships/p:Relationship') as $rel) {
            $id=$rel->getAttribute('Id');
            if ($id==='' || isset($map[$id])) { throw new RuntimeException('PI_OFFICE_RELATION_ID_HOLD'); }
            $map[$id]=[$rel->getAttribute('Type'),$rel->getAttribute('Target'),$rel->getAttribute('TargetMode')];
        }
        $shared=[];
        if (isset($this->seen['xl/sharedStrings.xml'])) {
            $doc=$this->xml($zip,'xl/sharedStrings.xml',self::S,'sst');
            $xp=$this->xp($doc,'s',self::S);
            foreach ($xp->query('/s:sst/s:si') as $item) {
                if (count($shared)>=25000) { throw new RuntimeException('PI_OFFICE_SHARED_STRING_LIMIT_HOLD'); }
                $shared[]=$this->text($xp,'./s:t|./s:r/s:t',$item);
            }
        }
        $bx=$this->xp($book,'s',self::S); $fragments=[]; $sheets=[]; $parts=[];
        foreach ($bx->query('/s:workbook/s:sheets/s:sheet') as $sheet) {
            $name=$sheet->getAttribute('name'); $id=$sheet->getAttributeNS(self::R,'id');
            if ($name==='' || isset($sheets[$name]) || count($sheets)>=128 || !isset($map[$id])) {
                throw new RuntimeException('PI_OFFICE_SHEET_IDENTITY_HOLD');
            }
            [$type,$target,$mode]=$map[$id];
            if ($type!==self::R.'/worksheet' || ($mode!=='' && $mode!=='Internal')
                || !preg_match('~\A(?:/xl/)?worksheets/[A-Za-z0-9_-]+\.xml\z~D',$target)) {
                throw new RuntimeException('PI_OFFICE_SHEET_RELATION_HOLD');
            }
            $part=str_starts_with($target,'/')?substr($target,1):'xl/'.$target;
            if (isset($parts[$part])) { throw new RuntimeException('PI_OFFICE_DUPLICATE_SHEET_PART_HOLD'); }
            $parts[$part]=true; $sheets[$name]=['part'=>$part,'visibility'=>$sheet->getAttribute('state')?:'visible'];
            $doc=$this->xml($zip,$part,self::S,'worksheet'); $xp=$this->xp($doc,'s',self::S); $cells=[];
            foreach ($xp->query('/s:worksheet/s:sheetData/s:row/s:c') as $cell) {
                $address=$cell->getAttribute('r'); $type=$cell->getAttribute('t')?:'n';
                if (!preg_match('/\A[A-Z]{1,3}[1-9][0-9]{0,6}\z/D',$address) || isset($cells[$address])) {
                    throw new RuntimeException('PI_OFFICE_CELL_IDENTITY_HOLD');
                }
                preg_match('/^([A-Z]+)([0-9]+)$/D',$address,$coords);
                $column=0;foreach(str_split($coords[1]) as $letter){$column=$column*26+ord($letter)-64;}
                if($column>16384||(int)$coords[2]>1048576||$cell->parentNode->getAttribute('r')!==$coords[2]){
                    throw new RuntimeException('PI_OFFICE_CELL_COORDINATE_HOLD');
                }
                $cells[$address]=true;
                $raw=$this->text($xp,'./s:v',$cell); $formula=$xp->query('./s:f',$cell)->length>0;
                $value=$raw;
                if ($type==='s') {
                    if (!preg_match('/\A(?:0|[1-9][0-9]{0,5})\z/D',$raw) || !isset($shared[(int)$raw])) {
                        throw new RuntimeException('PI_OFFICE_SHARED_STRING_HOLD');
                    }
                    $value=$shared[(int)$raw];
                } elseif ($type==='inlineStr') {
                    $value=$this->text($xp,'./s:is/s:t|./s:is/s:r/s:t',$cell);
                } elseif (!in_array($type,['n','b','e','str','d'],true)) {
                    throw new RuntimeException('PI_OFFICE_CELL_TYPE_HOLD');
                }
                $cells[$address]=['nonempty'=>$value!==''||$formula];
                $fragments[]=$this->fragment($part.'#'.$address,$value,[
                    'kind'=>'worksheet_cell','sheet'=>$name,'cell'=>$address,'storage_type'=>$type,
                    'raw_value'=>$raw,'formula_present'=>$formula,
                    'value_status'=>$formula?'CACHED_FORMULA_NOT_VERIFIED':'RAW_STORAGE_VALUE_NOT_INTERPRETED',
                    'style_index'=>$cell->getAttribute('s'),
                ]);
            }
            $sheets[$name]['merged_ranges']=$this->sheetMerges($xp,$part,$cells);
            $sheets[$name]['merged_range_count']=count($sheets[$name]['merged_ranges']);
        }
        if (!$sheets) { throw new RuntimeException('PI_OFFICE_NO_SHEETS_HOLD'); }
        return ['fragments'=>$fragments,'sheets'=>$sheets,'limitations'=>[
            'NO_FORMULA_EVALUATION','NO_STYLE_DATE_OR_UNIT_INTERPRETATION','NO_MERGED_CELL_PROPAGATION',
            'NO_CHART_IMAGE_OR_EXTERNAL_LINK_EXTRACTION','HIDDEN_SHEETS_INCLUDED_WITH_VISIBILITY_METADATA']];
    }
}
