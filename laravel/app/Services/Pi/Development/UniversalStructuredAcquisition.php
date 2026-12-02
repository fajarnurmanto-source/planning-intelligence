<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;
use DOMDocument;
use DOMXPath;
use DOMElement;

/** Local structured-source acquisition; bounded, read-only, no remote resolution. */
final class UniversalStructuredAcquisition
{
    private const MAX_BYTES=8000000;
    private const MAX_RECORDS=25000;
    public function acquire(string $id,string $path,string $sha):array
    {
        $sha=strtoupper($sha);
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z/D',$id)
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||!is_readable($path)
            ||filesize($path)>self::MAX_BYTES)throw new RuntimeException('PI_STRUCTURED_SOURCE_HOLD');
        $raw=file_get_contents($path,false,null,0,self::MAX_BYTES+1);
        if($raw===false||strlen($raw)>self::MAX_BYTES||strtoupper(hash('sha256',$raw))!==$sha)
            throw new RuntimeException('PI_STRUCTURED_HASH_HOLD');
        $text=str_starts_with($raw,"\xEF\xBB\xBF")?substr($raw,3):$raw;
        if(!preg_match('//u',$text)||str_contains($text,"\0"))throw new RuntimeException('PI_STRUCTURED_ENCODING_HOLD');
        $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        $scenario=match($ext){'csv','tsv'=>'A10','html','htm'=>'A11','json','xml'=>'A12',default=>throw new RuntimeException('PI_STRUCTURED_FORMAT_HOLD')};
        $methods=[];
        $wrap=function(callable $parse)use($id,$sha):array{
            $cells=$parse();
            if($cells===null||!count($cells))return ['state'=>'HOLD','reason'=>'NO_COMPLETE_SUPPORTED_STRUCTURE','source_sha256'=>$sha,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            $records=[];
            foreach($cells as [$locator,$value,$kind]){
                if(count($records)>=self::MAX_RECORDS||strlen($locator)>512||strlen($value)>65536)
                    throw new RuntimeException('PI_STRUCTURED_LIMIT_HOLD');
                $records[]=['evidence_id'=>strtoupper(hash('sha256',$sha."\0".$locator)),'document_id'=>$id,
                    'source_sha256'=>$sha,'locator'=>$locator,'kind'=>$kind,'text'=>$value,
                    'text_sha256'=>strtoupper(hash('sha256',$value)),'status'=>'EXTRACTED_CANDIDATE'];
            }
            return ['state'=>'CANDIDATE','source_sha256'=>$sha,'records'=>$records,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        };
        if(in_array($ext,['csv','tsv'],true)){
            // Try alternatives, but never choose a dialect solely by record count.
            $delimiters=$ext==='tsv'?['TAB'=>"\t",'COMMA'=>',','SEMICOLON'=>';']:['COMMA'=>',','SEMICOLON'=>';','TAB'=>"\t"];
            foreach($delimiters as $name=>$delimiter)$methods['DELIMITED_'.$name]=fn()=>$wrap(fn()=>$this->delimited($text,$delimiter));
        }elseif($ext==='json'){
            $methods['JSON_TREE']=fn()=>$wrap(fn()=>$this->json($text));
        }elseif($ext==='xml'){
            $methods['XML_TREE']=fn()=>$wrap(fn()=>$this->xml($text));
        }else{
            $methods['HTML_TABLE_DOM']=fn()=>$wrap(fn()=>$this->html($text));
        }
        $r=(new UniversalAcquisitionRecovery)->execute($scenario,$sha,$methods,function(array $r)use($sha,$id):array{
            $seen=[];
            foreach($r['records'] as $v){
                if(isset($seen[$v['locator']])||$v['source_sha256']!==$sha||$v['document_id']!==$id
                    ||$v['text_sha256']!==strtoupper(hash('sha256',$v['text']))
                    ||$v['evidence_id']!==strtoupper(hash('sha256',$sha."\0".$v['locator'])))
                    return ['valid'=>false,'reason'=>'RECORD_INTEGRITY_HOLD'];
                $seen[$v['locator']]=true;
            }
            return ['valid'=>true];
        });
        if(strtoupper(hash_file('sha256',$path))!==$sha)throw new RuntimeException('PI_STRUCTURED_SOURCE_DRIFT_HOLD');
        $r['format']=$ext;$r['source_mutation']=false;$r['qualification']='CANDIDATE_ONLY_NOT_REAL_ACCEPTANCE';
        $r['coverage']='SUPPORTED_STRUCTURES_ONLY';$r['semantic_accuracy']='NOT_ASSESSED';
        return $r;
    }

    private function delimited(string $text,string $d):?array
    {
        // Strict quote grammar, including escaped quotes and embedded newlines.
        $rows=[];$row=[];$field='';$state='START';$width=null;$n=strlen($text);
        for($i=0;$i<$n;$i++){
            $c=$text[$i];
            if($state==='QUOTED'){
                if($c==='"'){
                    if(($text[$i+1]??null)==='"'){$field.='"';$i++;}
                    else $state='AFTER_QUOTE';
                }else $field.=$c;
                continue;
            }
            if($c===$d||$c==="\r"||$c==="\n"){
                $row[]=$field;$field='';$state='START';
                if($c===$d)continue;
                if($c==="\r"&&($text[$i+1]??null)==="\n")$i++;
                $rows[]=$row;$row=[];
                if(count($rows)>self::MAX_RECORDS)return null;
                continue;
            }
            if($state==='AFTER_QUOTE')return null;
            if($c==='"'){
                if($state!=='START')return null;
                $state='QUOTED';
            }else{$field.=$c;$state='PLAIN';}
        }
        if($state==='QUOTED')return null;
        if($row||$field!==''||$state!=='START'){$row[]=$field;$rows[]=$row;}
        if(count($rows)<2)return null;
        $out=[];
        foreach($rows as $i=>$r){
            $width??=count($r);
            if($width<2||count($r)!==$width)return null;
            foreach($r as $j=>$v){
                if(count($out)>=self::MAX_RECORDS)throw new RuntimeException('PI_STRUCTURED_LIMIT_HOLD');
                $out[]=['delimited#row='.($i+1).'/column='.($j+1),$v,'cell'];
            }
        }
        return $out;
    }

    private function json(string $text):?array
    {
        // Preserve number lexemes and reject duplicate object keys; never coerce to float.
        $i=0;$n=strlen($text);$out=[];
        $ws=static function()use(&$i,$n,$text){while($i<$n&&str_contains(" \r\n\t",$text[$i]))$i++;};
        $string=static function()use(&$i,$n,$text):?string{
            if(($text[$i]??null)!=='"')return null;
            $start=$i++;
            while($i<$n){
                if($text[$i]==='\\'){$i+=2;continue;}
                if($text[$i++]==='"'){
                    try{$v=json_decode(substr($text,$start,$i-$start),false,64,JSON_THROW_ON_ERROR);return is_string($v)?$v:null;}
                    catch(\JsonException){return null;}
                }
            }
            return null;
        };
        $walk=function(string $path,int $depth)use(&$walk,&$i,$n,$text,&$out,$ws,$string):bool{
            if($depth>48||strlen($path)>500||count($out)>=self::MAX_RECORDS)return false;
            $ws();$c=$text[$i]??'';
            if($c==='{'||$c==='['){
                $object=$c==='{';$close=$object?'}':']';$i++;$ws();
                if(($text[$i]??null)===$close){$i++;$out[]=[$path,$object?'{}':'[]',$object?'empty_object':'empty_array'];return true;}
                $seen=[];$index=0;
                while($i<$n){
                    $ws();
                    if($object){
                        $key=$string();if($key===null||isset($seen['k:'.$key]))return false;
                        $seen['k:'.$key]=true;$ws();if(($text[$i++]??null)!==':')return false;
                        $key=str_replace(['~','/'],['~0','~1'],$key);
                    }else{$key=(string)$index++;}
                    if(!$walk($path.'/'.$key,$depth+1))return false;
                    $ws();$sep=$text[$i++]??null;
                    if($sep===$close)return true;
                    if($sep!==',')return false;
                }
                return false;
            }
            if($c==='"'){$v=$string();if($v===null)return false;$kind='string';}
            elseif(preg_match('/\G(?:-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null)/A',$text,$m,0,$i)){
                $v=$m[0];$i+=strlen($v);$kind=match($v){'true','false'=>'boolean','null'=>'null',default=>'number_lexeme'};
            }else return false;
            $out[]=[$path,$v,$kind];return true;
        };
        if(!$walk('json#',0))return null;
        $ws();return $i===$n?$out:null;
    }

    private function dom(string $text,bool $html):?DOMDocument
    {
        // No DTD, external entities, network or executable content.
        if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$text)||str_contains($text,'<?xml-stylesheet'))return null;
        $doc=new DOMDocument;
        $old=libxml_use_internal_errors(true);
        try{
            $ok=$html?$doc->loadHTML('<?xml encoding="UTF-8">'.$text,LIBXML_NONET):$doc->loadXML($text,LIBXML_NONET);
            $errors=libxml_get_errors();
            // HTML4 parser may reject valid HTML5 tags; conservatively HOLD on parser errors.
            foreach($errors as $e)if($e->level>=LIBXML_ERR_ERROR)return null;
            return $ok?$doc:null;
        }finally{libxml_clear_errors();libxml_use_internal_errors($old);}
    }

    private function xml(string $text):?array
    {
        $doc=$this->dom($text,false);if(!$doc||!$doc->documentElement)return null;
        $out=[];$walk=function(DOMElement $el,string $path,int $depth)use(&$walk,&$out):bool{
            if($depth>48||strlen($path)>480||count($out)>=self::MAX_RECORDS)return false;
            foreach($el->attributes as $a)$out[]=[$path.'/@'.rawurlencode($a->nodeName),$a->value,'attribute'];
            $children=0;$index=0;
            foreach($el->childNodes as $child){
                $index++;
                if($child instanceof DOMElement){
                    $children++;
                    if(!$walk($child,$path.'/'.rawurlencode($child->nodeName).'['.$index.']',$depth+1))return false;
                }elseif(in_array($child->nodeType,[XML_TEXT_NODE,XML_CDATA_SECTION_NODE],true)){
                    $out[]=[$path.'/text()['.$index.']',$child->nodeValue,'text'];
                }elseif(!in_array($child->nodeType,[XML_COMMENT_NODE],true))return false;
                if(count($out)>self::MAX_RECORDS)return false;
            }
            if(!$el->hasChildNodes())$out[]=[$path,'','empty_element'];
            return count($out)<=self::MAX_RECORDS;
        };
        $root=$doc->documentElement;
        return $walk($root,'xml#/'.rawurlencode($root->nodeName).'[1]',0)?$out:null;
    }

    private function html(string $text):?array
    {
        $doc=$this->dom($text,true);if(!$doc)return null;
        $xp=new DOMXPath($doc);
        if($xp->query('//script|//iframe|//object|//embed|//table//table')->length)return null;
        $out=[];
        foreach($xp->query('//table') as $i=>$table){
            $rows=$xp->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr',$table);
            $width=null;
            foreach($rows as $j=>$row){
                $cells=$xp->query('./th|./td',$row);
                $width??=$cells->length;
                if(!$width||$cells->length!==$width)return null;
                foreach($cells as $k=>$cell){
                    // Span and nested structures require a distinct qualified adapter.
                    foreach(['rowspan','colspan'] as $attr)
                        if($cell->hasAttribute($attr)&&$cell->getAttribute($attr)!=='1')return null;
                    if($xp->query('.//br|.//img|.//input|.//select|.//textarea',$cell)->length)return null;
                    if(count($out)>=self::MAX_RECORDS)throw new RuntimeException('PI_STRUCTURED_LIMIT_HOLD');
                    $out[]=['html#table='.($i+1).'/row='.($j+1).'/column='.($k+1),$cell->textContent,$cell->nodeName==='th'?'header_cell':'cell'];
                }
            }
        }
        return $out?:null;
    }
}
