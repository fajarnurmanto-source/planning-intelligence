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
    private function withHeldCell(array $c):array {
        $r=$c['records'][0];$loc='pdf#page=1/block=2/engine-cell=1';
        $r['locator']=$loc;$r['kind']='pdf_engine_unverified_cell';
        $r['text']='Peraturan Daerah Kota Yogyakarta Nomor 4 Tahun 2024; lihat Tabel 2.1';
        $r['text_sha256']=strtoupper(hash('sha256',$r['text']));
        $r['evidence_id']=strtoupper(hash('sha256',$c['source_sha256']."\0".$loc));
        $r['metadata']=['page'=>1,'engine'=>'mineru','table_locator'=>'pdf#page=1/block=2',
            'structure_state'=>'STRUCTURE_REVIEW_REQUIRED','engine_cell_index'=>1];
        $c['records'][]=$r;$c['fragment_count']++;
        $c['coverage']['table_holds']=[['page'=>1,'locator'=>'pdf#page=1/block=2',
            'state'=>'STRUCTURE_REVIEW_REQUIRED','reported_cells'=>1]];
        return $c;
    }
    public function test_held_cells_are_retained_but_not_interpreted_as_references():void {
        $source=$this->withHeldCell($this->catalogue('source-held',[1=>['BAB II']]));
        $target=$this->catalogue('target-held',[1=>['PERATURAN DAERAH KOTA YOGYAKARTA','NOMOR 4 TAHUN 2024']]);
        $p=new PlanningNarrativeStructure;
        $structure=$p->build($source);
        self::assertSame('STRUCTURE_REVIEW_REQUIRED',$structure['line_assignments'][1]['kind']);
        self::assertSame($source['records'][1]['evidence_id'],$structure['line_assignments'][1]['evidence_id']);
        self::assertSame([], $p->tableReferences($source)['relations']);
        $i=new PublicationIdentityHints;
        self::assertSame([], $i->fromCatalogue($source,$source['source_sha256'])['headings']);
        $refs=$i->explicitReferences($source,[$target]);
        self::assertSame([], $refs['relations']);
        self::assertSame(1,$refs['unreviewed_source_lines']);
    }
    public function test_missing_hold_metadata_does_not_bypass_narrative_contract():void {
        $c=$this->withHeldCell($this->catalogue('missing-held',[1=>['BAB II']]));
        $c['coverage']['table_holds']=[];
        $this->expectExceptionMessage('PI_PLAN_STRUCTURE_LINE_HOLD');
        (new PlanningNarrativeStructure)->build($c);
    }
    public function test_out_of_range_held_cell_does_not_bypass_identity_contract():void {
        $c=$this->withHeldCell($this->catalogue('invalid-held',[1=>['BAB II']]));
        $c['coverage']['table_holds'][0]['reported_cells']=0;
        $this->expectExceptionMessage('IDENTITY_LOCATOR_HOLD');
        (new PublicationIdentityHints)->fromCatalogue($c,$c['source_sha256']);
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
