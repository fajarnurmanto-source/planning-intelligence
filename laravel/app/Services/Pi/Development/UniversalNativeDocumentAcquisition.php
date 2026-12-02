<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;

/** Read-only entry point for U1 native document acquisition. */
final class UniversalNativeDocumentAcquisition
{
    public function acquire(string $id,string $path,string $sha,?int $pages=null):array
    {
        $sha=strtoupper($sha);
        $format=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        $scenario=match($format){
            'pdf'=>'A01','xlsx'=>'A08','docx'=>'A09',
            default=>throw new RuntimeException('PI_NATIVE_FORMAT_HOLD')
        };
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$sha)||!is_file($path)||!is_readable($path)
            ||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_SOURCE_HOLD');
        $reader=new DocumentEvidenceCatalogue;
        $coverage=null;
        $receipt=(new UniversalAcquisitionRecovery)->execute($scenario,$sha,[
            'NATIVE_CATALOGUE'=>function()use($reader,$id,$path,$sha,$pages,&$coverage):array{
                $c=$reader->read($id,$path,$sha,$pages);
                $coverage=$c['coverage'];
                return ['state'=>$c['records']?'CANDIDATE':'HOLD','reason'=>'EMPTY_CATALOGUE',
                    'source_sha256'=>$c['source_sha256'],'records'=>$c['records'],
                    'fragment_count'=>$c['fragment_count'],'coverage'=>$coverage,
                    'numeric_admission'=>$c['numeric_admission'],'production_admission'=>$c['production_admission']];
            }
        ],function(array $r)use($id,$sha,$format,$pages):array{
            return $this->validate($r,$id,$sha,$format,$pages);
        });
        if(!is_file($path)||strtoupper(hash_file('sha256',$path))!==$sha)
            throw new RuntimeException('PI_NATIVE_SOURCE_DRIFT_HOLD');
        $receipt['coverage']=$coverage;
        $receipt['fallback_availability']='NO_QUALIFIED_ALTERNATIVE_REGISTERED';
        $receipt['source_mutation']=false;
        $receipt['semantic_accuracy']='NOT_ASSESSED';
        $receipt['qualification']='CANDIDATE_ONLY_NOT_REAL_ACCEPTANCE';
        return $receipt;
    }

    private function validate(array $r,string $id,string $sha,string $format,?int $pages):array
    {
        $fail=static fn($reason)=>['valid'=>false,'reason'=>$reason];
        if(count($r['records'])!==($r['fragment_count']??null))return $fail('FRAGMENT_DENOMINATOR_HOLD');
        $coverage=$r['coverage']??[];
        if($format==='pdf'&&(($coverage['scope']??null)!=='ALL_NATIVE_TEXT_LINES'
            ||($coverage['physical_pages']??null)!==$pages
            ||($coverage['native_line_count']??null)!==count($r['records'])
            ||($coverage['omitted_native_lines']??null)!==0))
            return $fail('PDF_COVERAGE_HOLD');
        if($format!=='pdf'&&($coverage['scope']??null)!=='SUPPORTED_PARTS_ONLY')return $fail('OFFICE_COVERAGE_HOLD');
        $seen=[];$page=0;$line=0;
        foreach($r['records'] as $v){
            $loc=$v['locator']??null;$text=$v['text']??null;
            if(!is_string($loc)||!is_string($text)||isset($seen[$loc])
                ||($v['document_id']??null)!==$id||($v['source_sha256']??null)!==$sha
                ||($v['status']??null)!=='EXTRACTED_CANDIDATE'
                ||strtoupper(hash('sha256',$text))!==($v['text_sha256']??null)
                ||strtoupper(hash('sha256',$sha."\0".$loc))!==($v['evidence_id']??null))
                return $fail('RECORD_INTEGRITY_HOLD');
            $seen[$loc]=true;
            if($format==='pdf'){
                if(!preg_match('/\Apdf#page=([1-9]\d*)\/line=([1-9]\d*)\z/D',$loc,$m))return $fail('PDF_LOCATOR_HOLD');
                $p=(int)$m[1];$n=(int)$m[2];
                if(!(($p===$page&&$n===$line+1)||($p===$page+1&&$n===1)))return $fail('PDF_ORDER_HOLD');
                $page=$p;$line=$n;
            }
        }
        if($format==='pdf'&&$page!==$pages)return $fail('PDF_PAGE_HOLD');
        return ['valid'=>true];
    }
}
