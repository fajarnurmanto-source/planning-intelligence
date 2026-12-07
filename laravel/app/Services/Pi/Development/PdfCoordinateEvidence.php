<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Read-only Poppler geometry evidence, not a certified table transcription. */
final class PdfCoordinateEvidence
{
    public function read(string $path,string $sha,int $pages,?int $firstPage=null,?int $lastPage=null):array
    {
        $first=$firstPage??1;$last=$lastPage??$pages;
        if(($firstPage===null)!==($lastPage===null)||$first<1||$last<$first||$last>$pages
            ||($firstPage!==null&&$last-$first+1>20))throw new RuntimeException('PI_COORD_RANGE_HOLD');
        if(!is_file($path)||is_link($path)||!is_readable($path)||filesize($path)>80*1024*1024
            ||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||strtoupper(hash_file('sha256',$path))!==$sha
            ||$pages<1||$pages>10000)throw new RuntimeException('PI_COORD_SOURCE_HOLD');
        $attempts=[];$deadline=hrtime(true)+150_000_000_000;
        foreach((new NativePdfAnnexIntelligence)->extractorCommands($path) as $candidate){
            $remaining=($deadline-hrtime(true))/1e9;
            if($remaining<=0)break;
            $argv=$candidate['argv'];$idx=array_search('-layout',$argv,true);
            if($idx===false)throw new RuntimeException('PI_COORD_COMMAND_HOLD');
            $argv[$idx]='-bbox-layout';
            if($firstPage!==null)array_splice($argv,$idx+1,0,['-f',(string)$first,'-l',(string)$last]);
            $proc=null;
            try{
                $proc=new Process($argv);$proc->setTimeout(min(60,$remaining));
                $xml='';$stderr=0;
                $proc->run(static function(string $type,string $chunk)use(&$xml,&$stderr,$proc):void{
                    if($type===Process::OUT){
                        if(strlen($xml)+strlen($chunk)>40_000_000)throw new RuntimeException('PI_COORD_SIZE_HOLD');
                        $xml.=$chunk;$proc->clearOutput();
                    }else{
                        $stderr+=strlen($chunk);$proc->clearErrorOutput();
                        if($stderr>65536)throw new RuntimeException('PI_COORD_STDERR_HOLD');
                    }
                });
                if(!$proc->isSuccessful()){$attempts[]=['method'=>$candidate['label'],'state'=>'EXIT_HOLD'];continue;}
                $r=$this->parse($xml,$sha,$last-$first+1,$first,$pages);
                if(strtoupper(hash_file('sha256',$path))!==$sha)throw new RuntimeException('PI_COORD_SOURCE_DRIFT_HOLD');
                $attempts[]=['method'=>$candidate['label'],'state'=>'GEOMETRY_CANDIDATE'];
                return $r+['attempts'=>$attempts,'engine'=>$candidate['label']];
            }catch(\Exception $e){
                if($e->getMessage()==='PI_COORD_SOURCE_DRIFT_HOLD')throw $e;
                $attempts[]=['method'=>$candidate['label'],'state'=>'EXTRACT_OR_VALIDATE_HOLD','reason'=>str_starts_with($e->getMessage(),'PI_COORD_')?$e->getMessage():'PROCESS_HOLD'];
            }finally{if($proc&&$proc->isRunning())$proc->stop(0.5);}
        }
        return ['schema'=>'PI_PDF_COORDINATE_V1','source_sha256'=>$sha,'state'=>'NO_VALID_METHOD_HOLD','attempts'=>$attempts,'pages'=>[],'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    public function parse(string $xml,string $sha,int $expectedPages,int $firstPage=1,?int $documentPages=null):array
    {
        $documentPages??=$expectedPages;
        if($firstPage<1||$documentPages<1||$documentPages>10000||$expectedPages<1
            ||$firstPage+$expectedPages-1>$documentPages)throw new RuntimeException('PI_COORD_RANGE_HOLD');
        if(strlen($xml)>40_000_000||!preg_match('//u',$xml)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha)
            ||$expectedPages<1||$expectedPages>10000)throw new RuntimeException('PI_COORD_CONTRACT_HOLD');
        // Poppler emits a fixed XHTML doctype; remove only that literal declaration.
        $xml=preg_replace('~<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1\.0 Transitional//EN"\s+"http://www\.w3\.org/TR/xhtml1/DTD/xhtml1-transitional\.dtd">~','',$xml,1);
        if(preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$xml))throw new RuntimeException('PI_COORD_XML_HOLD');
        $doc=new DOMDocument;$old=libxml_use_internal_errors(true);
        try{if(!$doc->loadXML($xml,LIBXML_NONET))throw new RuntimeException('PI_COORD_XML_HOLD');}
        finally{libxml_clear_errors();libxml_use_internal_errors($old);}
        $xp=new DOMXPath($doc);
        $nodes=$xp->query('//*[local-name()="page"]');
        if($nodes->length!==$expectedPages)throw new RuntimeException('PI_COORD_PAGE_COUNT_HOLD');
        $pages=[];$total=0;
        foreach($nodes as $i=>$page){
            $w=$this->number($page->getAttribute('width'));$h=$this->number($page->getAttribute('height'));
            if($w<=0||$h<=0||$w>20000||$h>20000)throw new RuntimeException('PI_COORD_DIMENSIONS_HOLD');
            $words=[];$lines=[];
            foreach($xp->query('.//*[local-name()="line"]',$page) as $j=>$line){
                $ids=[];
                foreach($xp->query('./*[local-name()="word"]',$line) as $word){
                    if(++$total>250000)throw new RuntimeException('PI_COORD_WORD_LIMIT_HOLD');
                    $b=array_map(fn($a)=>$this->number($word->getAttribute($a)),['xMin','yMin','xMax','yMax']);
                    if($b[0]<-1||$b[1]<-1||$b[2]>$w+1||$b[3]>$h+1||$b[2]<=$b[0]||$b[3]<=$b[1])
                        throw new RuntimeException('PI_COORD_BOX_HOLD');
                    $text=$word->textContent;
                    if($text===''||strlen($text)>65536)throw new RuntimeException('PI_COORD_WORD_HOLD');
                    $loc='pdf#page='.($firstPage+$i).'/word='.(count($words)+1);
                    $id=strtoupper(hash('sha256',$sha."\0".$loc));
                    $words[]=['evidence_id'=>$id,'locator'=>$loc,'text'=>$text,'text_sha256'=>strtoupper(hash('sha256',$text)),'box'=>$b];
                    $ids[]=$id;
                }
                if($ids)$lines[]=['line'=>$j+1,'word_ids'=>$ids];
            }
            if(count($words)!==$xp->query('.//*[local-name()="word"]',$page)->length)throw new RuntimeException('PI_COORD_WORD_DENOMINATOR_HOLD');
            $pages[]=['page'=>$firstPage+$i,'width'=>$w,'height'=>$h,'orientation'=>$w>$h?'LANDSCAPE':'PORTRAIT_OR_SQUARE',
                'words'=>$words,'lines'=>$lines]+self::reviewFlags($words);
        }
        return ['schema'=>'PI_PDF_COORDINATE_V1','source_sha256'=>$sha,'state'=>'CANDIDATE_ONLY','physical_pages'=>$expectedPages,'word_count'=>$total,
            'pages'=>$pages,'first_page'=>$firstPage,'last_page'=>$firstPage+$expectedPages-1,'document_physical_pages'=>$documentPages,'rotation_correction'=>'NOT_PERFORMED','grid_detection'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    private function number(string $v):float
    {
        if(!preg_match('/\A-?\d+(?:\.\d+)?\z/D',$v)||!is_finite((float)$v))throw new RuntimeException('PI_COORD_NUMBER_HOLD');
        return (float)$v;
    }

    /** Linear-time exact co-location and explicit Unicode replacement checks.
     * Not an arbitrary geometric overlap or font-decoding classifier. */
    public static function reviewFlags(array $words):array
    {
        $pairs=[];$boxes=[];$duplicates=0;$conflicts=0;$encoding=0;
        foreach($words as $word){
            $text=$word['text'];
            $box=json_encode(array_map('floatval',$word['box']),JSON_THROW_ON_ERROR);
            $pair=json_encode([$box,$text],JSON_THROW_ON_ERROR);
            if(isset($pairs[$pair]))$duplicates++;
            $pairs[$pair]=true;
            if(isset($boxes[$box])&&$boxes[$box]!==$text)$conflicts++;
            $boxes[$box]??=$text;
            if(str_contains($text,"\u{FFFD}"))$encoding++;
        }
        return ['exact_duplicate_box_count'=>$duplicates,'conflicting_colocated_word_count'=>$conflicts,
            'replacement_character_word_count'=>$encoding,'state'=>match(true){
                !$words=>'OCR_REQUIRED',
                $duplicates>0||$conflicts>0=>'OVERLAP_REVIEW_REQUIRED',
                $encoding>0=>'ENCODING_REVIEW_REQUIRED',
                default=>'GEOMETRY_CANDIDATE'
            }];
    }

    /**
     * Bounded geometric review signals, not proof of text identity or reading order.
     * Preserve the position candidate baseline; mark affected word IDs for review.
     * Samples contain evidence IDs and geometry, never word contents.
     */
    public static function overlapDiagnostic(array $words):array
    {
        $buckets=[];$boxes=[];$work=0;$limit=250000;$cell=32.0;$samples=[];$count=0;
        $same=0;$different=0;$affected=[];$conflicting=[];
        $finish=static function(bool $limited)use(&$samples,&$count,&$work,&$same,&$different,&$affected,&$conflicting):array{
            return ['state'=>$limited?'DIAGNOSTIC_LIMIT_HOLD':'DIAGNOSTIC_ONLY',
                'observed_pairs'=>$count,'same_text_pairs'=>$same,'different_text_pairs'=>$different,
                'affected_word_ids'=>array_keys($affected),'conflicting_word_ids'=>array_keys($conflicting),
                'sample_pairs'=>$samples,'work'=>$work,'complete'=>!$limited];
        };
        foreach($words as $i=>$word){
            $b=array_map('floatval',$word['box']);
            $x0=(int)floor($b[0]/$cell);$x1=(int)floor($b[2]/$cell);
            $y0=(int)floor($b[1]/$cell);$y1=(int)floor($b[3]/$cell);
            if(($x1-$x0+1)*($y1-$y0+1)>4096)return $finish(true);
            $area=($b[2]-$b[0])*($b[3]-$b[1]);$seen=[];
            for($x=$x0;$x<=$x1;$x++){
                for($y=$y0;$y<=$y1;$y++){
                    if(++$work>$limit)return $finish(true);
                    $key=$x.':'.$y;
                    foreach($buckets[$key]??[] as $j){
                        if(++$work>$limit)return $finish(true);
                        if(isset($seen[$j]))continue;
                        $seen[$j]=true;$a=$boxes[$j];
                        if($a===$b)continue;
                        $w=min($a[2],$b[2])-max($a[0],$b[0]);
                        $h=min($a[3],$b[3])-max($a[1],$b[1]);
                        if($w<=0||$h<=0)continue;
                        $other=($a[2]-$a[0])*($a[3]-$a[1]);
                        $fraction=$w*$h/max($area,$other);
                        if($fraction<0.70)continue;
                        $count++;
                        $identical=$words[$j]['text']===$word['text'];
                        if($identical)$same++;else $different++;
                        foreach([$words[$j]['evidence_id']??null,$word['evidence_id']??null] as $id){
                            if(!is_string($id))continue;
                            $affected[$id]=true;if(!$identical)$conflicting[$id]=true;
                        }
                        if(count($samples)<8)$samples[]=[
                            'word_ids'=>[$words[$j]['evidence_id']??null,$word['evidence_id']??null],
                            'boxes'=>[$a,$b],'intersection_fraction'=>round($fraction,6),
                            'same_text'=>$words[$j]['text']===$word['text'],
                            'lexeme_bytes'=>[strlen($words[$j]['text']),strlen($word['text'])]
                        ];
                    }
                    $buckets[$key][]=$i;
                }
            }
            $boxes[$i]=$b;
        }
        return $finish(false);
    }

    /** Explicit Unicode damage/suspicion signals, never a text repair. */
    public static function encodingSignals(string $text):array
    {
        if(!preg_match('//u',$text))return ['INVALID_UTF8'];
        $signals=[];
        if(str_contains($text,"\u{FFFD}"))$signals[]='REPLACEMENT_CHARACTER';
        if(preg_match('/[\x{0000}-\x{0008}\x{000B}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u',$text))$signals[]='UNEXPECTED_CONTROL';
        if(preg_match('/[\x{E000}-\x{F8FF}\x{F0000}-\x{FFFFD}\x{100000}-\x{10FFFD}]/u',$text))$signals[]='PRIVATE_USE_GLYPH';
        if(preg_match('/[\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}]/u',$text))$signals[]='NONCHARACTER';
        // Common UTF-8-as-Latin-1 signatures may also be legitimate text.
        if(preg_match('/[\x{00C2}\x{00C3}][\x{0080}-\x{00BF}]/u',$text))$signals[]='POSSIBLE_MOJIBAKE';
        return $signals;
    }

    /** Preserve original geometry order; flag strongly reversed adjacent
     * Latin words on one horizontal baseline, not RTL or cross-line order. */
    public static function textReview(array $page):array
    {
        $byId=[];$encoding=[];$order=[];$reversed=0;
        foreach($page['words'] as $word){
            $id=$word['evidence_id'];$byId[$id]=$word;
            $signals=self::encodingSignals($word['text']);
            if($signals)$encoding[]=['evidence_id'=>$id,'signals'=>$signals];
        }
        foreach($page['lines'] as $line){
            $previous=null;
            foreach($line['word_ids'] as $id){
                $word=$byId[$id];
                $latin=preg_match('/\A[\p{Latin}\p{M}\p{N}\p{P}\p{Zs}]+\z/u',$word['text'])===1
                    &&preg_match('/\p{Latin}/u',$word['text'])===1;
                if($previous!==null&&$latin){
                    $a=$previous['box'];$b=$word['box'];
                    $vertical=min($a[3],$b[3])-max($a[1],$b[1]);
                    if($vertical>=0.8*max($a[3]-$a[1],$b[3]-$b[1])&&$b[2]+1.0<=$a[0]){
                        $reversed++;
                        $order[$previous['evidence_id']]=true;$order[$id]=true;
                    }
                }
                $previous=$latin?$word:null;
            }
        }
        return ['encoding_fragments'=>$encoding,'reversed_latin_pairs'=>$reversed,
            'reading_order_word_ids'=>array_keys($order),'reading_order_resolution'=>'NOT_PERFORMED'];
    }

}
