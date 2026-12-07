<?php
declare(strict_types=1);
namespace Tests\Unit;

use App\Services\Pi\Development\DocumentEvidenceCatalogue;
use App\Services\Pi\Development\PlanningNarrativeStructure;
use App\Services\Pi\Discovery\PublicationIdentityHints;
use PHPUnit\Framework\TestCase;

final class UnifiedPdfReferenceTest extends TestCase
{
    private function catalogue(string $id,array $pages):array {
        $sha=strtoupper(hash('sha256',$id));$records=[];
        foreach($pages as $p=>$blocks)foreach($blocks as $i=>$text){
            $loc="pdf#page=$p/block=".($i+1);
            $records[]=['document_id'=>$id,'source_sha256'=>$sha,'locator'=>$loc,'text'=>$text,
                'kind'=>'pdf_engine_text','status'=>'EXTRACTED_CANDIDATE',
                'evidence_id'=>strtoupper(hash('sha256',$sha."\0".$loc)),
                'text_sha256'=>strtoupper(hash('sha256',$text)),
                'metadata'=>['page'=>$p,'engine'=>'mineru']];
        }
        return ['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','format'=>'pdf','document_id'=>$id,
            'source_sha256'=>$sha,'fragment_count'=>count($records),'records'=>$records,
            'coverage'=>['scope'=>'UNIFIED_PDF_ENGINE','physical_pages'=>count($pages),
                'selected_pages'=>array_keys($pages),'complete_document_scope'=>true],
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
    public function test_references_keep_original_engine_evidence_identity():void {
        $source=$this->catalogue('source',[1=>['BAB II','2.1 Evaluasi Program',
            'Lihat Tabel 2.1 untuk rincian pembangunan daerah.',
            'Tabel 2.1 Indikator pembangunan daerah',
            'Peraturan Daerah Kota Yogyakarta Nomor 4 Tahun 2024 menjadi dasar.']]);
        $target=$this->catalogue('target',[1=>['PERATURAN DAERAH KOTA YOGYAKARTA',
            'NOMOR 4 TAHUN 2024','TENTANG RENCANA PEMBANGUNAN JANGKA PANJANG DAERAH']]);
        $r=(new PlanningNarrativeStructure)->tableReferences($source);
        self::assertSame('EXPLICIT_TABLE_REFERENCE_CANDIDATE',$r['relations'][0]['state']);
        self::assertSame($source['records'][2]['evidence_id'],$r['relations'][0]['source_evidence_id']);
        self::assertSame('pdf#page=1/block=4',$r['relations'][0]['targets'][0]['locator']);
        $r=(new PublicationIdentityHints)->explicitReferences($source,[$target]);
        self::assertSame('EXPLICIT_REFERENCE_CANDIDATE',$r['relations'][0]['state']);
        self::assertSame($source['records'][4]['evidence_id'],$r['relations'][0]['source_evidence_id']);
        self::assertContains($target['records'][0]['evidence_id'],$r['relations'][0]['targets'][0]['heading_evidence_ids']);
    }
    public function test_partial_catalogue_cannot_claim_complete_cross_document_scope():void {
        $c=$this->catalogue('partial',[1=>['BAB I']]);$c['coverage']['complete_document_scope']=false;
        $this->expectExceptionMessage('PI_REFERENCE_CATALOGUE_SCOPE_HOLD');
        (new PublicationIdentityHints)->explicitReferences($c,[]);
    }
    public function test_changed_text_does_not_pass_reference_integrity():void {
        $c=$this->catalogue('tampered',[1=>['BAB I']]);$c['records'][0]['text']='BAB II';
        $this->expectExceptionMessage('PI_PLAN_STRUCTURE_LINE_HOLD');
        (new PlanningNarrativeStructure)->tableReferences($c);
    }
}
