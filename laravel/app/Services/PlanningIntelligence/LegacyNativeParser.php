<?php
declare(strict_types=1);

namespace App\Services\PlanningIntelligence;

use App\Services\Pi\Development\OfficeDocumentEvidence;
use RuntimeException;
use Symfony\Component\Process\Process;

final class LegacyNativeParser
{
    public const NAME = 'planning-intelligence-deterministic';
    public const VERSION = '0.1A.3-PHP-NATIVE-1';
    public const CONFIG = ['normalize_whitespace'=>true,'pdf_text_mode'=>'poppler_bbox_layout','pdf_sort'=>true,'include_page_units'=>true,'xlsx_include_formula_text'=>true,'max_source_units'=>250000];

    public static function canonical(mixed $value, bool $spaced = false): string
    {
        if ($value instanceof \stdClass || (is_array($value) && !array_is_list($value))) {
            $a=(array)$value; ksort($a,SORT_STRING); $parts=[];
            foreach ($a as $k=>$v) {$parts[]=self::canonical((string)$k).($spaced?': ':':').self::canonical($v,$spaced);}
            return '{'.implode($spaced?', ':',',$parts).'}';
        }
        if (is_array($value)) {return '['.implode($spaced?', ':',',array_map(fn($v)=>self::canonical($v,$spaced),$value)).']';}
        return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_LINE_TERMINATORS|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
    }
    public static function digest(mixed $value): string {return hash('sha256',self::canonical($value));}
    public static function fingerprint(string $sha): string
    {
        return self::digest(['input_sha256'=>$sha,'parser_name'=>self::NAME,'parser_version'=>self::VERSION,'parser_config_sha256'=>self::digest(self::CONFIG)]);
    }
    private array $units=[];
    private string $sha;
    private function add(string $type, ?int $parent, ?int $ordinal, ?int $page, array $locator, string $path, ?string $raw=null): int
    {
        if(count($this->units)>=250000||strlen($raw??'')>1000000){throw new RuntimeException('NATIVE_UNIT_LIMIT_HOLD');}
        $normalized=preg_replace('/\s+/u',' ',trim($raw??''));
        if($normalized===null){throw new RuntimeException('INVALID_UTF8');}
        $normalized=trim($normalized);
        $content=$normalized!==''?hash('sha256',$normalized):self::digest(['unit_type'=>$type,'locator'=>$locator,'structural_path'=>$path]);
        $u=['unit_type'=>$type,'sequence_index'=>count($this->units),'parent_sequence_index'=>$parent,'ordinal_in_parent'=>$ordinal,'page_start'=>$page,'page_end'=>$page,'section_path'=>[],'locator'=>$locator,'structural_path'=>$path,'content_sha256'=>$content];
        $fp=$u;unset($fp['structural_path']);
        $u['unit_fingerprint']=self::digest($fp+['input_sha256'=>$this->sha,'parser_name'=>self::NAME,'parser_version'=>self::VERSION]);
        $u['raw_text']=$raw;$u['normalized_text']=$normalized!==''?$normalized:null;
        $this->units[]=$u;return $u['sequence_index'];
    }
    private function pdf(string $path): int
    {
        $exe=getenv('PI_VISUAL_PDFTOTEXT')?:'pdftotext';
        $proc=new Process([$exe,'-bbox-layout','-enc','UTF-8',$path,'-']);$proc->setTimeout(180);$xml='';
        $proc->run(function($type,$chunk)use(&$xml,$proc):void {
            if($type===Process::OUT){$xml.=$chunk;if(strlen($xml)>40000000){throw new RuntimeException('PDF_OUTPUT_LIMIT_HOLD');}$proc->clearOutput();}
        });
        if(!$proc->isSuccessful()){throw new RuntimeException('PDF_EXTRACT_HOLD');}
        $xml=preg_replace('~<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1\.0 Transitional//EN"\s+"http://www\.w3\.org/TR/xhtml1/DTD/xhtml1-transitional\.dtd">~','',$xml,1);
        if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml)){throw new RuntimeException('PDF_XML_HOLD');}
        $doc=new \DOMDocument;
        if(!@$doc->loadXML($xml,LIBXML_NONET)){throw new RuntimeException('PDF_XML_HOLD');}
        $xp=new \DOMXPath($doc);$pages=$xp->query('//*[local-name()="page"]');
        if(!$pages->length||$pages->length>10000){throw new RuntimeException('PDF_PAGE_COUNT_HOLD');}
        foreach($pages as $i=>$p){
            $n=$i+1;$base="pdf/page[$n]";$parent=$this->add('PAGE',null,null,$n,['format'=>'pdf','page'=>$n],$base);$ordinal=0;
            foreach($xp->query('.//*[local-name()="block"]',$p) as $b){
                $lines=[];
                foreach($xp->query('.//*[local-name()="line"]',$b) as $line){$words=[];foreach($xp->query('./*[local-name()="word"]',$line) as $w){$words[]=$w->textContent;}$lines[]=implode(' ',$words);}
                $raw=trim(implode("\n",$lines));if($raw===''){continue;}$bbox=[];
                foreach(['xMin','yMin','xMax','yMax'] as $k){$v=$b->getAttribute($k);if(!is_numeric($v)||!is_finite((float)$v)){throw new RuntimeException('PDF_BBOX_HOLD');}$bbox[]=round((float)$v,3);}
                if($bbox[2]<$bbox[0]||$bbox[3]<$bbox[1]){throw new RuntimeException('PDF_BBOX_HOLD');}
                ++$ordinal;$this->add('TEXT_BLOCK',$parent,$ordinal,$n,['format'=>'pdf','page'=>$n,'bbox'=>$bbox,'block_ordinal'=>$ordinal],$base."/text_block[$ordinal]",$raw);
            }
        }
        return $pages->length;
    }
    private function office(string $path,string $ext): void
    {
        $inv=(new OfficeDocumentEvidence)->read($path,$this->sha);
        if($ext==='docx'){
            if(array_intersect($inv['limitations'],['NON_WORD_BODY_BLOCK','WRAPPED_BODY_BLOCK','COMPLEX_WORD_LAYOUT_OR_FIELDS_REQUIRE_REVIEW'])){throw new RuntimeException('DOCX_LAYOUT_PARITY_HOLD');}
            $table=[];$p=0;$t=0;$block=0;$flush=function()use(&$table,&$t,&$block):void{
                if(!$table){return;}++$t;++$block;$base="docx/body/table[$t]";$rows=[];
                foreach($table as $cells){$rows[]=implode(' | ',array_map(fn($f)=>trim(preg_replace('/\s+/u',' ',$f['text'])),$cells));}
                $parent=$this->add('TABLE',null,$t,null,['format'=>'docx','block_index'=>$block,'table_index'=>$t],$base,implode("\n",$rows));
                foreach($table as $r=>$cells){$row=$this->add('TABLE_ROW',$parent,$r,null,['format'=>'docx','table_index'=>$t,'row_index'=>$r],$base."/row[$r]",$rows[$r-1]);
                    foreach($cells as $c=>$f){$this->add('TABLE_CELL',$row,$c,null,['format'=>'docx','table_index'=>$t,'row_index'=>$r,'column_index'=>$c],$base."/row[$r]/cell[$c]",$f['text']);}}
                $table=[];
            };
            $key=null;
            foreach($inv['fragments'] as $f){
                if($f['kind']==='paragraph'){$flush();$key=null;++$block;if(trim($f['text'])===''){continue;}++$p;$this->add('PARAGRAPH',null,$p,null,['format'=>'docx','block_index'=>$block,'paragraph_index'=>$p,'style'=>null],"docx/body/paragraph[$p]",$f['text']);continue;}
                if($f['kind']!=='table_cell'||($f['nested_table_count']??0)>0||$f['column_start']!==$f['column_end']||($f['row_grid_before']??0)||($f['row_grid_after']??0)||(($f['vertical_merge']??'none')!=='none')){throw new RuntimeException('DOCX_COMPLEX_TABLE_PARITY_HOLD');}
                if($key!==$f['table_locator']){$flush();$key=$f['table_locator'];}
                $table[$f['row']][$f['column_start']]=$f;
            }
            $flush();
        } else {
            $bySheet=[];
            foreach($inv['fragments'] as $f){if($f['formula_present']){throw new RuntimeException('XLSX_FORMULA_PARITY_HOLD');}if($f['text']===''){continue;}
                if($f['storage_type']==='d'||($f['storage_type']==='n'&&!in_array($f['style_index'],['','0'],true))){throw new RuntimeException('XLSX_TYPED_DATE_PARITY_HOLD');}
                preg_match('/^([A-Z]+)([0-9]+)$/D',$f['cell'],$m);$c=0;foreach(str_split($m[1]) as $l){$c=$c*26+ord($l)-64;}
                $f['type']=match($f['storage_type']){'s','inlineStr','str'=>'s','b'=>'b','e'=>'e',default=>'n'};if($f['type']==='b'){$f['text']=$f['text']==='1'?'TRUE':'FALSE';}
                $f['column']=$c;$bySheet[$f['sheet']][(int)$m[2]][$c]=$f;}
            $i=0;foreach($inv['sheets'] as $name=>$meta){++$i;$base="xlsx/sheet[$i:$name]";$loc=['format'=>'xlsx','sheet_index'=>$i,'sheet_name'=>$name];$parent=$this->add('SHEET',null,$i,null,$loc,$base,$name);
                $rows=$bySheet[$name]??[];ksort($rows);
                foreach($rows as $r=>$cells){ksort($cells);$parts=[];foreach($cells as $f){$parts[]=$f['cell'].'='.$f['text'];}$row=$this->add('TABLE_ROW',$parent,$r,null,$loc+['row'=>$r],$base."/row[$r]",implode(' | ',$parts));
                    foreach($cells as $c=>$f){$this->add('TABLE_CELL',$row,$c,null,$loc+['row'=>$r,'column'=>$c,'coordinate'=>$f['cell'],'data_type'=>$f['type']],$base.'/cell['.$f['cell'].']',$f['text']);}}
            }
        }
    }
    public function parse(string $path,string $sha,string $ext): array
    {
        if(!is_file($path)||is_link($path)||!hash_equals(strtolower($sha),hash_file('sha256',$path))||filesize($path)>80*1024*1024){throw new RuntimeException('NATIVE_SOURCE_PIN_HOLD');}
        $this->units=[];$this->sha=strtolower($sha);$ext=strtolower($ext);$pages=null;
        if($ext==='pdf'){$pages=$this->pdf($path);}elseif(in_array($ext,['docx','xlsx'],true)){$this->office($path,$ext);}else{throw new RuntimeException('Unsupported deterministic parser format: '.$ext);}
        if(!hash_equals($this->sha,hash_file('sha256',$path))){throw new RuntimeException('NATIVE_SOURCE_DRIFT_HOLD');}
        return ['page_count'=>$pages,'source_unit_count'=>count($this->units),'result_sha256'=>self::digest(array_column($this->units,'unit_fingerprint')),'units'=>$this->units];
    }
}
