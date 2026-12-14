<?php
declare(strict_types=1);
namespace Tests\Unit;
use App\Services\Pi\Development\HtmlTableFootnoteReview;
use PHPUnit\Framework\TestCase;
final class HtmlTableFootnoteReviewTest extends TestCase
{
    public function test_unique_reciprocal_table_note_and_negative_controls():void
    {
        $html='<html><body><table><tr><td>Alpha<sup id="fnref:5"><a href="#fn:5">5</a></sup></td></tr></table><ol><li id="fn:5">Note <a href="#fnref:5">back</a></li></ol></body></html>';
        $path=tempnam(sys_get_temp_dir(),'pi-html-note-');
        try{
            foreach(['valid','duplicate','no-back','outside-cell'] as $mode){
                $v=match($mode){
                    'duplicate'=>str_replace('</ol>','<li id="fn:5">duplicate</li></ol>',$html),
                    'no-back'=>str_replace('href="#fnref:5"','href="#other"',$html),
                    'outside-cell'=>str_replace(['<table><tr><td>','</td></tr></table>'],['<p>','</p>'],$html),
                    default=>$html};
                file_put_contents($path,$v);
                $r=(new HtmlTableFootnoteReview)->review($path,strtoupper(hash('sha256',$v)));
                self::assertCount($mode==='valid'?1:0,$r['references']);
                self::assertSame(0,$r['numeric_admission']);
                self::assertSame('DENIED',$r['production_admission']);
                if(in_array($mode,['duplicate','no-back'],true))self::assertCount(1,$r['holds']);
            }
        }finally{unlink($path);}
    }
}
