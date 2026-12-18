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
    public function acquire(string $id,string $path,string $sha,bool $isolateHtmlTables=false):array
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
        $methods=[];$tableHolds=[];
        $wrap=function(callable $parse)use($id,$sha):array{
            $cells=$parse();
            if($cells===null||!count($cells))return ['state'=>'HOLD','reason'=>'NO_COMPLETE_SUPPORTED_STRUCTURE','source_sha256'=>$sha,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            $records=[];
            foreach($cells as $entry){
                [$locator,$value,$kind]=$entry;
                $metadata=$entry[3]??null;
                if(count($records)>=self::MAX_RECORDS||strlen($locator)>512||strlen($value)>65536)
                    throw new RuntimeException('PI_STRUCTURED_LIMIT_HOLD');
                $records[]=['evidence_id'=>strtoupper(hash('sha256',$sha."\0".$locator)),'document_id'=>$id,
                    'source_sha256'=>$sha,'locator'=>$locator,'kind'=>$kind,'text'=>$value,
                    'text_sha256'=>strtoupper(hash('sha256',$value)),'status'=>'EXTRACTED_CANDIDATE']+($metadata===null?[]:['metadata'=>$metadata]);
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
            $methods['HTML_TABLE_DOM']=function()use($wrap,$text,$isolateHtmlTables,&$tableHolds){return $wrap(function()use($text,$isolateHtmlTables,&$tableHolds){return $this->html($text,$isolateHtmlTables,$tableHolds);});};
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
        $r['coverage']=$scenario==='A11'?'PARSED_DOM_TABLE_GRID_ONLY':'SUPPORTED_STRUCTURES_ONLY';$r['semantic_accuracy']='NOT_ASSESSED';
        if($scenario==='A11'&&$isolateHtmlTables){$r['table_holds']=$tableHolds;$r['coverage']='SELECTED_SUPPORTED_DOM_TABLES_ONLY';}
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

    /** Parsed DOM table structure, not CSS/rendered layout. Spans retain one physical value. */
    private function html(string $text,bool $isolate=false,array &$holds=[]):?array
    {
        if(preg_match('/<!\s*ENTITY\b|<\?xml-stylesheet/i',$text)
            ||preg_match('/<!\s*DOCTYPE\b(?!\s+html\s*>)/i',$text))return null;
        // Reuse the same inert native HTML5 parser as the lexical DOM evidence reader.
        $doc=StructuredDocumentEvidence::htmlDocument($text);
        if($doc===null){
            if(class_exists(\Dom\HTMLDocument::class))return null;
            $doc=$this->dom(preg_replace('/<!DOCTYPE\s+html\s*>/i','',$text),true);
        }
        if(!$doc)return null;
        $out=[];$tableCount=0;$slots=0;$nodeCount=0;
        $tag=static fn(object $n):string=>$n->nodeType===1?strtolower($n->localName??$n->nodeName):'';
        $children=static function(object $n,array $names)use($tag):array{
            $out=[];foreach($n->childNodes as $c)if(in_array($tag($c),$names,true))$out[]=$c;return $out;
        };
        $span=static function(object $c,string $name,int $remaining):?int{
            if(!$c->hasAttribute($name))return 1;
            $raw=$c->getAttribute($name);
            if(!preg_match('/\A(?:0|[1-9]\d{0,3})\z/D',$raw))return null;
            $v=(int)$raw;
            if($name==='rowspan'&&$v===0)return $remaining;
            return $v>=1&&$v<=1024?$v:null;
        };
        $tables=function(object $table,string $prefix,int $depth)use(&$tables,&$out,&$slots,&$tableCount,&$nodeCount,$tag,$children,$span):bool{
            if($depth>12||strlen($prefix)>380||++$tableCount>1024)return false;
            // Source DOM order, not visually reordered thead/tfoot. Rowspan cannot cross row groups.
            $groups=[];$direct=[];
            foreach($table->childNodes as $node){
                $name=$tag($node);
                if($name==='tr'){$direct[]=$node;continue;}
                if(in_array($name,['thead','tbody','tfoot'],true)){
                    if($direct){$groups[]=$direct;$direct=[];}
                    $group=$children($node,['tr']);if($group)$groups[]=$group;
                }
            }
            if($direct)$groups[]=$direct;
            $rowNum=0;
            foreach($groups as $gi=>$rows){
                $occupied=[];
                foreach($rows as $ri=>$row){
                    $rowNum++;$col=1;$ordinal=0;
                    if($rowNum>25000)return false;
                    foreach($children($row,['th','td']) as $cell){
                        ++$ordinal;
                        while(isset($occupied[$col])&&$occupied[$col]>=$ri)$col++;
                        $cs=$span($cell,'colspan',1);$rs=$span($cell,'rowspan',count($rows)-$ri);
                        if($cs===null||$rs===null||$rs>count($rows)-$ri||$col+$cs-1>1024
                            ||($slots+=$cs*$rs)>250000)return false;
                        for($c=$col;$c<$col+$cs;$c++){
                            if(isset($occupied[$c])&&$occupied[$c]>=$ri)return false;
                            $occupied[$c]=$ri+$rs-1;
                        }
                        $value='';$nested=[];
                        $walk=function(object $n,int $level)use(&$walk,&$value,&$nested,&$nodeCount,$tag):bool{
                            if($level>64||++$nodeCount>250000)return false;
                            $name=$tag($n);
                            if($name==='table'){$nested[]=$n;return true;}
                            if(in_array($name,['script','style','iframe','object','embed','img','input','select','textarea','template','svg','math','br'],true))return false;
                            if($n->nodeType===3||$n->nodeType===4){$value.=(string)$n->nodeValue;return strlen($value)<=65536;}
                            foreach($n->childNodes as $child)if(!$walk($child,$level+1))return false;
                            return true;
                        };
                        foreach($cell->childNodes as $node)if(!$walk($node,1))return false;
                        if(count($out)>=self::MAX_RECORDS)throw new RuntimeException('PI_STRUCTURED_LIMIT_HOLD');
                        // Existing unmerged cell locators remain identical. Spans use actual start coordinate.
                        $loc=$prefix.'/row='.$rowNum.'/column='.$col;
                        $out[]=[$loc,$value,$tag($cell)==='th'?'header_cell':'cell',
                            ['table_locator'=>$prefix,'row_group'=>$gi+1,'row'=>$rowNum,'physical_cell'=>$ordinal,
                            'row_start'=>$rowNum,'row_end'=>$rowNum+$rs-1,'column_start'=>$col,'column_end'=>$col+$cs-1,
                            'declared_rowspan'=>$cell->hasAttribute('rowspan')?$cell->getAttribute('rowspan'):null,
                            'declared_colspan'=>$cell->hasAttribute('colspan')?$cell->getAttribute('colspan'):null,
                            'nested_table_count'=>count($nested),'layout_scope'=>'PARSED_DOM_GRID_ONLY','value_propagation'=>'NOT_PERFORMED']];
                        foreach($nested as $k=>$child)if(!$tables($child,$loc.'/table='.($k+1),$depth+1))return false;
                        $col+=$cs;
                    }
                }
            }
            return $rowNum>0;
        };
        $rootTables=[];
        $find=function(object $n,int $depth)use(&$find,&$rootTables,&$nodeCount,$tag):bool{
            if($depth>64||++$nodeCount>250000)return false;
            $name=$tag($n);
            if($name==='table'){$rootTables[]=$n;return count($rootTables)<=1024;}
            if(in_array($name,['script','style','template','iframe','object','embed','svg','math'],true))return true;
            foreach($n->childNodes as $child)if(!$find($child,$depth+1))return false;
            return true;
        };
        if(!$find($doc,0))return null;
        foreach($rootTables as $i=>$table){
            $prefix='html#table='.($i+1);$before=count($out);
            if(!$tables($table,$prefix,1)){
                if(!$isolate)return null;
                $out=array_slice($out,0,$before);
                $holds[]=['table_locator'=>$prefix,'state'=>'UNSUPPORTED_OR_AMBIGUOUS_TABLE_HOLD'];
                // Global resource counters are never reset by recovery.
                if($nodeCount>250000||$slots>250000||$tableCount>1024)return null;
            }
        }
        return $out?:null;
    }
}
