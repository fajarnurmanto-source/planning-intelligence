<?php
declare(strict_types=1);

namespace App\Services\Pi\Development;

use RuntimeException;

/** Local candidate reader using PHP's native JSON and DOM parsers; no execution or remote retrieval. */
final class StructuredDocumentEvidence
{
    private const MAX_BYTES=2_000_000;
    private const MAX_FRAGMENTS=25000;

    public function read(string $path,string $sha,string $format):array
    {
        if(!in_array($format,['json','xml','html','htm'],true)||!is_file($path)||is_link($path)
            ||!is_readable($path)||!preg_match('/\A[A-Fa-f0-9]{64}\z/D',$sha)){
            throw new RuntimeException('PI_STRUCTURED_SOURCE_PIN_HOLD');
        }
        $bytes=file_get_contents($path,false,null,0,self::MAX_BYTES+1);
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>self::MAX_BYTES
            ||!hash_equals(strtoupper($sha),strtoupper(hash('sha256',$bytes)))){
            throw new RuntimeException('PI_STRUCTURED_SOURCE_PIN_HOLD');
        }
        $bom=str_starts_with($bytes,"\xEF\xBB\xBF")?3:0;
        $text=substr($bytes,$bom);
        if($text===''||str_contains($text,"\0")||!preg_match('//u',$text)){
            throw new RuntimeException('PI_STRUCTURED_ENCODING_HOLD');
        }
        $format=$format==='htm'?'html':$format;
        $fragments=[];
        $add=static function(string $locator,string $kind,string $value,array $metadata=[])use(&$fragments):void{
            if(strlen($locator)>512||strlen($value)>65536||!preg_match('//u',$value)
                ||count($fragments)>=self::MAX_FRAGMENTS){
                throw new RuntimeException('PI_STRUCTURED_FRAGMENT_LIMIT_HOLD');
            }
            $fragments[]=['locator'=>$locator,'kind'=>$kind,'text'=>$value,
                'text_sha256'=>strtoupper(hash('sha256',$value)),'metadata'=>$metadata];
        };
        if($format==='json'){
            $this->json($text,$bom,$add);
            $scope='ALL_JSON_LEXICAL_TOKENS';
        }else{
            $this->markup($text,$format,$add);
            $scope='PARSED_DOM_NODES_AND_ATTRIBUTES';
        }
        if(!$fragments){throw new RuntimeException('PI_STRUCTURED_EMPTY_HOLD');}
        return ['schema'=>'PI_STRUCTURED_EVIDENCE_INVENTORY_V1','format'=>$format,
            'source_sha256'=>strtoupper($sha),'fragment_count'=>count($fragments),'fragments'=>$fragments,
            'scope'=>$scope,'encoding'=>$bom?'UTF-8-BOM':'UTF-8','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Native validation precedes lexical indexing; preserve duplicate keys and numeric lexemes without coercion. */
    private function json(string $text,int $bom,callable $add):void
    {
        try{json_decode($text,false,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
        catch(\JsonException){throw new RuntimeException('PI_STRUCTURED_JSON_SYNTAX_HOLD');}
        $pattern=<<<'REGEX'
~\G(?:[ \t\r\n]++|"(?:[^"\\]++|\\.)*+"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null|[{}\[\],:])~s
REGEX;
        $offset=0;$length=strlen($text);$number=0;
        while($offset<$length){
            if(preg_match($pattern,$text,$match,0,$offset)!==1||$match[0]===''){
                throw new RuntimeException('PI_STRUCTURED_JSON_TOKEN_HOLD');
            }
            $raw=$match[0];$size=strlen($raw);$at=$offset+$bom;$offset+=$size;
            if(strspn($raw," \t\r\n")===$size){continue;}
            $kind=match(true){
                $raw[0]==='"'=>'json_string',
                $raw==='true'||$raw==='false'=>'json_boolean',
                $raw==='null'=>'json_null',
                $size===1&&str_contains('{}[],:',$raw)=>'json_punctuation',
                default=>'json_number'
            };
            $value=$kind==='json_string'?json_decode($raw,false,64,JSON_THROW_ON_ERROR):$raw;
            $add('json#byte='.$at,$kind,$value,['token_index'=>++$number,'byte_offset'=>$at,'byte_length'=>$size,
                'raw_token_sha256'=>strtoupper(hash('sha256',$raw)),'key_or_value'=>$kind==='json_string'?'NOT_CLASSIFIED':null]);
        }
    }


    /** Inert native HTML5 parse shared by lexical and table evidence readers. */
    public static function htmlDocument(string $text):?\Dom\HTMLDocument
    {
        if(!class_exists(\Dom\HTMLDocument::class))return null;
        try{return \Dom\HTMLDocument::createFromString($text,LIBXML_NOERROR,'UTF-8');}
        catch(\ValueError|\DOMException){return null;}
    }

    private function markup(string $text,string $format,callable $add):void
    {
        if($format==='xml'){
            // DTDs and custom entities are outside the supported source contract.
            if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$text)
                ||(preg_match('/\A\s*<\?xml\b[^?]*\bencoding\s*=\s*(["\'])([^"\']+)\1/i',$text,$m)
                    &&strcasecmp($m[2],'UTF-8')!==0)){
                throw new RuntimeException('PI_STRUCTURED_XML_UNSAFE_HOLD');
            }
            if(!class_exists(\DOMDocument::class)){throw new RuntimeException('PI_STRUCTURED_DOM_UNAVAILABLE_HOLD');}
            $previous=libxml_use_internal_errors(true);
            try{
                $doc=new \DOMDocument();
                $doc->resolveExternals=false;$doc->substituteEntities=false;$doc->validateOnParse=false;
                if(!$doc->loadXML($text,LIBXML_NONET)||$doc->doctype!==null){
                    throw new RuntimeException('PI_STRUCTURED_XML_SYNTAX_HOLD');
                }
            }finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
        }else{
            // Native PHP HTML5 parser, explicitly UTF-8; never use a browser or execute page scripts.
            if(!class_exists(\Dom\HTMLDocument::class)){throw new RuntimeException('PI_STRUCTURED_HTML5_UNAVAILABLE_HOLD');}
            $doc=self::htmlDocument($text);
            if($doc===null)throw new RuntimeException('PI_STRUCTURED_HTML_SYNTAX_HOLD');
        }
        $walk=function(object $node,string $locator,int $depth)use(&$walk,$add):void{
            if($depth>64){throw new RuntimeException('PI_STRUCTURED_DOM_DEPTH_HOLD');}
            $type=$node->nodeType;
            $kind=match($type){
                1=>'dom_element',3=>'dom_text',4=>'dom_cdata',7=>'dom_processing_instruction',
                8=>'dom_comment',10=>'dom_doctype',default=>null
            };
            if($kind===null){throw new RuntimeException('PI_STRUCTURED_DOM_NODE_HOLD');}
            $value=$type===1||$type===10?$node->nodeName:(string)$node->nodeValue;
            $add($locator,$kind,$value,['node_name'=>$node->nodeName,'namespace'=>$type===1?$node->namespaceURI:null,
                'normalized_dom'=>true]);
            if($type===1){
                $index=0;
                foreach($node->attributes as $attr){
                    $add($locator.'/attribute='.(++$index),'dom_attribute',(string)$attr->value,
                        ['node_name'=>$attr->nodeName,'namespace'=>$attr->namespaceURI,'normalized_dom'=>true]);
                }
            }
            $index=0;
            foreach($node->childNodes as $child){$walk($child,$locator.'/node='.(++$index),$depth+1);}
        };
        $index=0;
        foreach($doc->childNodes as $node){$walk($node,$format.'#node='.(++$index),1);}
    }
}
