<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Read-only local HTML footnote evidence. Only explicit unique in-document
 * fragment targets and reciprocal links qualify; no external fetch or text
 * substitution, no implied relationship from adjacent prose. */
final class HtmlTableFootnoteReview
{
    public function review(string $path,string $sha):array
    {
        $hold=static function():void{throw new RuntimeException('PI_HTML_TABLE_FOOTNOTE_SCOPE_HOLD');};
        if(is_link($path)||!is_file($path)||!is_readable($path)||!preg_match('/\A[A-F0-9]{64}\z/D',$sha))$hold();
        $raw=file_get_contents($path,false,null,0,8*1024*1024+1);
        if(!is_string($raw)||$raw===''||strlen($raw)>8*1024*1024||!hash_equals($sha,strtoupper(hash('sha256',$raw)))||!preg_match('//u',$raw))$hold();
        $dom=new DOMDocument;
        if(!$dom->loadHTML('<?xml encoding="UTF-8">'.$raw,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING|LIBXML_COMPACT))$hold();
        $xp=new DOMXPath($dom);$ids=[];
        foreach($xp->query('//*[@id]') as $el){
            $id=$el->getAttribute('id');if(strlen($id)>160)continue;
            $ids[$id][]=$el;
            if(count($ids)>25000)$hold();
        }
        $out=['schema'=>'PI_HTML_TABLE_FOOTNOTE_REVIEW_V1','source_sha256'=>$sha,'references'=>[],'holds'=>[],
            'state'=>'EXPLICIT_LOCAL_FRAGMENT_REVIEW_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED'];
        $count=0;
        foreach($xp->query('//table//a[starts-with(@href,"#")]') as $a){
            $target=rawurldecode(substr($a->getAttribute('href'),1));
            // Explicit footnote namespace and reference marker, not arbitrary links.
            if(!preg_match('/\A(?:fn[:_-]|footnote[:_-]?)[A-Za-z0-9_-]{1,80}\z/iD',$target))continue;
            if(++$count>512)$hold();
            $cell=$xp->query('ancestor::*[self::td or self::th][1]',$a)->item(0);
            $table=$xp->query('ancestor::table[1]',$a)->item(0);
            if(!$cell instanceof DOMElement||!$table instanceof DOMElement)continue;
            $refId=$a->getAttribute('id');
            if($refId===''){
                $parent=$xp->query('ancestor::sup[@id][1]',$a)->item(0);
                if($parent instanceof DOMElement)$refId=$parent->getAttribute('id');
            }
            $base=['target_id'=>$target,'reference_id'=>$refId,'cell_path'=>$cell->getNodePath(),'table_path'=>$table->getNodePath()];
            if($refId===''||count($ids[$refId]??[])!==1||count($ids[$target]??[])!==1){
                $out['holds'][]=$base+['reason'=>'MISSING_OR_AMBIGUOUS_FRAGMENT'];continue;
            }
            $note=$ids[$target][0];
            if($xp->query('ancestor::table',$note)->length||strtolower($note->tagName)!=='li'){
                $out['holds'][]=$base+['reason'=>'NOTE_CONTAINER_SCOPE'];continue;
            }
            $back=0;
            foreach($xp->query('.//a[starts-with(@href,"#")]',$note) as $link)
                if(rawurldecode(substr($link->getAttribute('href'),1))===$refId)$back++;
            $text=trim(preg_replace('/\s+/u',' ',$note->textContent)??'');
            if($back!==1||$text===''||strlen($text)>16000){
                $out['holds'][]=$base+['reason'=>'RECIPROCAL_REFERENCE_OR_TEXT_HOLD'];continue;
            }
            $out['references'][]=$base+['note_path'=>$note->getNodePath(),'note_text_sha256'=>strtoupper(hash('sha256',$text)),
                'state'=>'EXACT_EXPLICIT_RECIPROCAL_LINK','semantic_applicability'=>'NOT_ESTABLISHED'];
        }
        if(!hash_equals($sha,strtoupper(hash_file('sha256',$path))))$hold();
        return $out;
    }
}
