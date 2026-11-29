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

    public function read(string $path, string $expectedSha): array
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
            $result=$format==='docx'?$this->word($zip):$this->sheet($zip);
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

    private function word(ZipArchive $zip): array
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
                $fragments[]=$this->fragment('word/document.xml#paragraph='.$p,$this->text($xp,'.//w:t[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$block),['kind'=>'paragraph']);
            } elseif ($block->localName==='tbl') {
                $table++; $row=0;
                foreach ($xp->query('./w:tr',$block) as $tr) {
                    $row++; $cell=0;
                    foreach ($xp->query('./w:tc',$tr) as $tc) {
                        $cell++;
                        $paragraphs=[];
                        foreach ($xp->query('./w:p',$tc) as $para) {
                            $paragraphs[]=$this->text($xp,'.//w:t[not(ancestor::w:del) and not(ancestor::w:txbxContent)]',$para);
                        }
                        $fragments[]=$this->fragment("word/document.xml#table=$table/row=$row/cell=$cell",implode("\n",$paragraphs),
                            ['kind'=>'table_cell','column_semantics'=>'PHYSICAL_CELL_ORDINAL_ONLY']);
                    }
                }
            } elseif ($block->localName!=='sectPr') { $unsupported[]='WRAPPED_BODY_BLOCK'; }
        }
        if ($xp->query('//w:tbl//w:tbl|//w:gridSpan|//w:vMerge|//w:ins|//w:del|//w:txbxContent|//w:fldSimple|//w:instrText|//w:tab|//w:br|//w:drawing|//w:pict|//w:altChunk')->length>0) {
            $unsupported[]='COMPLEX_WORD_LAYOUT_OR_FIELDS_REQUIRE_REVIEW';
        }
        return ['fragments'=>$fragments,'limitations'=>array_values(array_unique(array_merge(
            ['MAIN_BODY_ONLY','NO_PHYSICAL_PAGE_MAPPING','NO_HEADER_FOOTNOTE_OR_VISUAL_EXTRACTION'],$unsupported)))];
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
                $fragments[]=$this->fragment($part.'#'.$address,$value,[
                    'kind'=>'worksheet_cell','sheet'=>$name,'cell'=>$address,'storage_type'=>$type,
                    'raw_value'=>$raw,'formula_present'=>$formula,
                    'value_status'=>$formula?'CACHED_FORMULA_NOT_VERIFIED':'RAW_STORAGE_VALUE_NOT_INTERPRETED',
                    'style_index'=>$cell->getAttribute('s'),
                ]);
            }
            $sheets[$name]['merged_range_count']=$xp->query('/s:worksheet/s:mergeCells/s:mergeCell')->length;
        }
        if (!$sheets) { throw new RuntimeException('PI_OFFICE_NO_SHEETS_HOLD'); }
        return ['fragments'=>$fragments,'sheets'=>$sheets,'limitations'=>[
            'NO_FORMULA_EVALUATION','NO_STYLE_DATE_OR_UNIT_INTERPRETATION','NO_MERGED_CELL_PROPAGATION',
            'NO_CHART_IMAGE_OR_EXTERNAL_LINK_EXTRACTION','HIDDEN_SHEETS_INCLUDED_WITH_VISIBILITY_METADATA']];
    }
}
