<?php
namespace Tests\Unit;

use App\Services\Pi\Development\DocumentStructureProfile;
use App\Services\Pi\Development\FullDocumentInventory;
use PHPUnit\Framework\TestCase;

final class DocumentStructureProfileTest extends TestCase
{
    public function test_candidates_do_not_merge_explanation_or_annex_into_body(): void
    {
        $d=(new FullDocumentInventory)->inventory("BAB I\nPasal 5A\n(1) Isi\n a. butir\n\f(2) lanjutan\n\fPENJELASAN\nPasal 5A\n\fLAMPIRAN II\n5.1.02.01.01.001\n\f",4);
        $r=(new DocumentStructureProfile)->profile(['source_sha256'=>str_repeat('A',64)]+$d);
        self::assertCount(5,$r['hierarchy_candidates']);
        self::assertSame('p1l2',$r['hierarchy_candidates'][4]['parent_candidate']);
        self::assertNull($r['hierarchy_candidates'][3]['parent_candidate']);
        self::assertCount(1,$r['annex_page_signals']);
        self::assertSame('NOT_PERFORMED',$r['table_reconstruction']);
        self::assertSame(0,$r['numeric_admission']);
    }
    public function test_duplicate_article_does_not_promote_unique_identity(): void
    {
        $d=(new FullDocumentInventory)->inventory("Pasal 1\nPasal 1\n\f",1);
        $r=(new DocumentStructureProfile)->profile(['source_sha256'=>str_repeat('B',64)]+$d);
        self::assertSame('AMBIGUOUS_REVIEW_REQUIRED',$r['hierarchy_candidates'][0]['state']);
        self::assertSame('AMBIGUOUS_REVIEW_REQUIRED',$r['hierarchy_candidates'][1]['state']);
    }

    public function test_untitled_annex_context_is_bounded_by_contiguous_observed_signals():void
    {
        $d=(new FullDocumentInventory)->inventory("LAMPIRAN II\n5.1.02.01.01.001\n\f5.1.02.01.01.002\n\f5.1.02.01.01.003\n\f\n\f5.1.02.01.01.004\n\fPENJELASAN\n5.1.02.01.01.005\n\fLAMPIRAN III\n\fPasal 9\n5.1.02.01.01.006\n\f",8);
        $input=['source_sha256'=>str_repeat('A',64)]+$d;
        $s=new DocumentStructureProfile;$base=$s->profile($input);$r=$s->profile($input,true);
        self::assertArrayNotHasKey('annex_context_review',$base);
        $contexts=$r['annex_context_review'];unset($r['annex_context_review']);
        self::assertSame($base,$r);
        self::assertSame([2,3],array_column($contexts,'page'));
        foreach($contexts as $c){
            self::assertSame(1,$c['heading_reference']['page']);
            self::assertSame('UNTITLED_ANNEX_CONTINUATION_CANDIDATE',$c['state']);
            self::assertSame('NOT_ESTABLISHED',$c['legal_membership']);
            self::assertNotEmpty($c['structural_signals']);
        }
    }

}
