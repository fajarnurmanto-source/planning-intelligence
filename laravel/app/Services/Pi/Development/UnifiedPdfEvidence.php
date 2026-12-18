<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use RuntimeException;
use Symfony\Component\Process\Process;

/** Experimental provider adapter. Keep geometry and literal values from the
 * engine. Domain interpretation consumes table rows, not guessed PDF geometry. */
final class UnifiedPdfEvidence
{
    /** Validate a quarantined literal without admitting its table geometry. */
    public static function isHeldCell(array $catalogue,array $record):bool
    {
        if(($record['kind']??null)!=='pdf_engine_unverified_cell'
            ||($catalogue['coverage']['scope']??null)!=='UNIFIED_PDF_ENGINE'
            ||!is_string($record['locator']??null)
            ||!preg_match('~\Apdf#page=([1-9]\d*)/block=([1-9]\d*)/engine-cell=([1-9]\d*)\z~D',$record['locator'],$m)
            ||($record['metadata']['page']??null)!==(int)$m[1]
            ||!in_array((int)$m[1],$catalogue['coverage']['selected_pages']??[],true)
            ||($record['metadata']['engine_cell_index']??null)!==(int)$m[3]
            ||($record['metadata']['structure_state']??null)!=='STRUCTURE_REVIEW_REQUIRED'
            ||($record['metadata']['table_locator']??null)!=='pdf#page='.$m[1].'/block='.$m[2])return false;
        foreach($catalogue['coverage']['table_holds']??[] as $hold){
            if(($hold['locator']??null)===$record['metadata']['table_locator']
                &&($hold['page']??null)===(int)$m[1]
                &&($hold['state']??null)==='STRUCTURE_REVIEW_REQUIRED'
                &&is_int($hold['reported_cells']??null)&&(int)$m[3]<=$hold['reported_cells'])return true;
        }
        return false;
    }

    /** Advisory only. Unknown or low RAM never blocks document intake. */
    public function resourceStatus():array
    {
        try{
            $python=getenv('PI_UNIFIED_PYTHON')?:'python';
            $p=new Process([$python,'-c','import psutil; print(psutil.virtual_memory().available)'],base_path(),null,null,4);
            $p->mustRun();
            $raw=trim($p->getOutput());
            if(!ctype_digit($raw))throw new RuntimeException('PI_RAM_PROBE_INVALID');
            $available=(int)$raw;
            return ['state'=>$available<4*1024**3?'LOW':'AVAILABLE','available_bytes'=>$available,'advisory_only'=>true];
        }catch(\Throwable){
            return ['state'=>'UNKNOWN','available_bytes'=>null,'advisory_only'=>true];
        }
    }

    public function observations(string $id,string $path,string $sha,int $physicalPages,array $selected=[],?callable $progress=null):array
    {
        $script=base_path('scripts/pi-unified-pdf.py');
        $python=getenv('PI_UNIFIED_PYTHON')?:'python';
        $out=tempnam(sys_get_temp_dir(),'pi-unified-');
        if($out===false)throw new RuntimeException('PI_UNIFIED_TEMP_UNAVAILABLE');
        try{
            $args=[$python,$script,$path,$out];
            if($selected)$args=array_merge($args,['--pages'],array_map('strval',$selected));
            $p=new Process($args,base_path(),null,null,1800);
            if($progress!==null||getenv('PI_UNIFIED_DIAGNOSTICS')==='true'){
                // Only adapter timing/page-count markers, never engine text or PDF data.
                $pending='';
                $p->mustRun(static function(string $type,string $chunk)use(&$pending,$progress):void{
                    if($type!==Process::OUT)return;
                    $pending.=$chunk;
                    $lines=explode("\n",$pending);$pending=array_pop($lines);
                    if(strlen($pending)>32768)$pending='';
                    foreach($lines as $line){
                        if(strlen($line)>32768||!preg_match('/\A(PI_PDF_ROUTE|PI_PDF_GROUP_START|PI_PDF_GROUP_DONE)=(.+)\z/D',trim($line),$m))continue;
                        $data=json_decode($m[2],true,16);
                        if(!is_array($data))continue;
                        if(getenv('PI_UNIFIED_DIAGNOSTICS')==='true')\Illuminate\Support\Facades\Log::info($m[1],['observation'=>$data]);
                        if($progress!==null)$progress($m[1],$data);
                    }
                });
            }else{$p->disableOutput();$p->mustRun();}
            if(!is_file($out)||filesize($out)>24*1024*1024)throw new RuntimeException('PI_UNIFIED_OUTPUT_SIZE');
            $d=json_decode(file_get_contents($out),true,96,JSON_THROW_ON_ERROR);
            if(($d['schema']??null)!=='PI_UNIFIED_PDF_V1'||($d['source_sha256']??null)!==$sha
                ||($d['physical_pages']??null)!==$physicalPages
                ||$d['selected_pages']!==($selected?:range(1,$physicalPages))
                ||array_column($d['pages'],'page')!==$d['selected_pages'])
                throw new RuntimeException('PI_UNIFIED_OUTPUT_SCOPE');
            return $d;
        }finally{if(is_file($out))unlink($out);}
    }

    public function read(string $id,string $path,string $sha,int $physicalPages,array $selected=[]):array
    {
        return $this->catalogue($id,$this->observations($id,$path,$sha,$physicalPages,$selected));
    }

    public function catalogue(string $id,array $d):array
    {
        $lastTable=null;
        return $this->catalogueSegment($id,$d,$lastTable);
    }

    /** Same derivation as the legacy catalogue, retaining only the prior table
     * across a server-verified contiguous observation boundary. */
    public function catalogueSegment(string $id,array $d,?array &$lastTable):array
    {
        $sha=$d['source_sha256'];$physicalPages=$d['physical_pages'];
            $records=[];$tables=[];$tableHolds=[];
            $add=function(string $locator,string $text,string $kind,array $metadata)use(&$records,$id,$sha):void{
                $records[]=['document_id'=>$id,'source_sha256'=>$sha,'locator'=>$locator,'text'=>$text,'kind'=>$kind,
                    'text_sha256'=>strtoupper(hash('sha256',$text)),'evidence_id'=>strtoupper(hash('sha256',$sha."\0".$locator)),
                    'status'=>'EXTRACTED_CANDIDATE','metadata'=>$metadata];
            };
            foreach($d['pages'] as $page){
                $n=$page['page'];
                foreach($page['blocks'] as $i=>$b){
                    $loc='pdf#page='.$n.'/block='.($i+1);
                    $meta=['page'=>$n,'engine'=>$page['engine'],'bbox'=>$b['bbox']??null,'coordinate_space'=>$b['coordinate_space']??null];
                    if($b['kind']!=='table'){
                        if(trim($b['text']??'')!=='')$add($loc,$b['text'],'pdf_engine_text',$meta+['label'=>$b['kind']]);
                        continue;
                    }
                    $cells=$b['cells'];$grid=[];$nr=0;$nc=0;
                     // Retain the immutable engine observation but isolate the
                     // demonstrably overwide empty-cell output from domain inference.
                     $wide=false;$wideColumns=0;$literalCount=0;
                     foreach($cells as $c){
                         foreach(['r','c','rs','cs'] as $k)if(!is_int($c[$k]??null))throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                         if(min($c['r'],$c['c'])<0||min($c['rs'],$c['cs'])<1||$c['r']>10000||$c['rs']>10000||$c['r']+$c['rs']>10000||!is_string($c['text']??null))
                             throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                         if($c['c']>100000||$c['cs']>100000)throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                         $end=$c['c']+$c['cs'];$wideColumns=max($wideColumns,$end);
                         if(trim($c['text'])!=='')$literalCount++;
                         if($end>200){
                             if(trim($c['text'])!==''||$c['rs']!==1||$c['cs']!==1)throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                             $wide=true;
                         }
                     }
                     if($wide){
                         // Never claim a corrected grid or infer a semantic relation
                         // from these cells. Preserve literal candidates individually.
                         $tableHolds[]=$meta+['locator'=>$loc,'reason'=>'ENGINE_EXCESS_EMPTY_COLUMNS','state'=>'STRUCTURE_REVIEW_REQUIRED',
                             'reported_columns'=>$wideColumns,'reported_cells'=>count($cells),'literal_cells'=>$literalCount];
                         $lastTable=null;
                         foreach($cells as $ci=>$c){
                             if(trim($c['text'])==='')continue;
                             $add($loc.'/engine-cell='.($ci+1),$c['text'],'pdf_engine_unverified_cell',$meta+[
                                 'table_locator'=>$loc,'structure_state'=>'STRUCTURE_REVIEW_REQUIRED','engine_cell_index'=>$ci+1]);
                         }
                         continue;
                     }
                    $anchorsByRow=[];
                    foreach($cells as $c){
                        foreach(['r','c','rs','cs'] as $k)if(!is_int($c[$k]??null))throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                        if(min($c['r'],$c['c'])<0||min($c['rs'],$c['cs'])<1||$c['r']+$c['rs']>10000||$c['c']+$c['cs']>200)
                            throw new RuntimeException('PI_UNIFIED_CELL_INVALID');
                        $anchorsByRow[$c['r']][]=$c;
                        $nr=max($nr,$c['r']+$c['rs']);$nc=max($nc,$c['c']+$c['cs']);
                        for($y=$c['r'];$y<$c['r']+$c['rs'];$y++)for($x=$c['c'];$x<$c['c']+$c['cs'];$x++){
                            if(isset($grid[$y][$x]))throw new RuntimeException('PI_UNIFIED_CELL_OVERLAP');
                            $grid[$y][$x]=$c['text'];
                        }
                    }
                    $continuation=($b['continues_prev']??false)&&$lastTable!==null&&$lastTable['page']===$n-1&&$lastTable['columns']===$nc;
                    $chain=$continuation?$lastTable['chain']:$loc;
                    $t=$meta+['locator'=>$loc,'chain'=>$chain,'rows'=>$nr,'columns'=>$nc,'physical_cells'=>count($cells),'continues_prev'=>$continuation];
                    $tables[]=$t;$lastTable=$t;
                    for($r=0;$r<$nr;$r++){
                        $row=[];for($c=0;$c<$nc;$c++)$row[]=$grid[$r][$c]??'';
                        $anchors=$anchorsByRow[$r]??[];
                        $add($loc.'/row='.($r+1),implode("\t",$row),'pdf_engine_table_row',$meta+[
                            'table_locator'=>$loc,'chain'=>$chain,'row'=>$r+1,'cells'=>$row,'cell_anchors'=>$anchors]);
                    }
                }
            }
            $catalogue=['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','document_id'=>$id,'format'=>'pdf','source_sha256'=>$sha,
                'fragment_count'=>count($records),'coverage'=>['scope'=>'UNIFIED_PDF_ENGINE','physical_pages'=>$physicalPages,
                    'selected_pages'=>$d['selected_pages'],'complete_document_scope'=>count($d['selected_pages'])===$physicalPages,
                    'engines'=>$d['engines'],'tables'=>$tables,'resource_advisories'=>$d['resource_advisories']],
                'source_rights'=>'NOT_ASSESSED','semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,
                'production_admission'=>'DENIED','records'=>$records];
            if($tableHolds){
                $catalogue['coverage']['table_holds']=$tableHolds;
                $catalogue['coverage']['structural_coverage']='PARTIAL_REVIEW_REQUIRED';
            }
            (new DocumentEvidenceCatalogue)->search($catalogue,'integrity-check',1);
            return $catalogue;
    }

    /** Small domain bridge, no reconstruction of table geometry. Header labels
     * establish year/role or amendment columns, never hard-coded document IDs. */
    public function domain(array $catalogue,int $version=2):array
    {
        $context=[];
        return $this->domainSegment($catalogue,$context,$version);
    }

    /** Context is derived from prior segments only; no client-supplied state. */
    public function domainSegment(array $catalogue,array &$context,int $version=2):array
    {
        (new DocumentEvidenceCatalogue)->search($catalogue,'integrity-check',1);
        if(!in_array($version,[1,2],true))throw new RuntimeException('PI_UNIFIED_DOMAIN_VERSION_UNSUPPORTED');
        $byTable=[];$planning=[];$fiscal=[];$scan=[];$nomenclature=[];
        foreach($catalogue['records'] as $r)
            if($r['kind']==='pdf_engine_table_row')$byTable[$r['metadata']['table_locator']][]=$r;
        $normalize=static fn($s)=>mb_strtolower(preg_replace('/\s+/u','',trim((string)$s)),'UTF-8');
        foreach($byTable as $rows){
            $chain=$rows[0]['metadata']['chain'];$columns=count($rows[0]['metadata']['cells']);
            $years=[];$roles=[];$amend=false;$performance=false;$nom=false;
            foreach(array_slice($rows,0,5) as $r){
                $cells=$r['metadata']['cells'];$joined=$normalize(implode(' ',$cells));
                foreach($cells as $i=>$v){
                    if(preg_match('/^20\d{2}$/D',trim($v)))$years[$i]=(int)$v;
                    if(in_array($normalize($v),['target','pagu'],true))$roles[$i]=strtoupper($normalize($v));
                }
                if(str_contains($joined,'sebelumperubahan')&&str_contains($joined,'setelahperubahan'))$amend=true;
                if(str_contains($joined,'satuan')&&str_contains($joined,'indikatorkinerja'))$performance=true;
                if($columns===9&&str_contains($joined,'nomenklatur')&&str_contains($joined,'indikator')&&str_contains($joined,'satuan'))$nom=true;
            }
            $planColumns=[];
            foreach($roles as $i=>$role)if(isset($years[$i]))$planColumns[$i]=[$years[$i],$role];
            if(!$planColumns)$planColumns=$context[$chain]['planColumns']??[];
            $code=$context[$chain]['code']??null;
            $accountContext=$context[$chain]['accountContext']??null;
            foreach($rows as $r){
                $c=$r['metadata']['cells'];$a=trim($c[0]??'');$label=trim($c[1]??'');
                $loc=$r['locator'];$ev=$r['evidence_id'];
                $basis=['locator'=>$loc,'evidence_id'=>$ev,'page'=>$r['metadata']['page']];
                if(preg_match('/^(\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4})(?=\s|$)/u',$a,$m))$code=$m[1];
                elseif(preg_match('/^\d\.\d{2}\.\d{2}(?:\.\d\.\d{2})?(?=\s|$)/u',$a))$code=null;
                if($code&&$planColumns&&preg_match('/\(([^()]*)\)\s*$/u',$label,$m)){
                    foreach($planColumns as $i=>[$year,$role])
                        if(isset($c[$i])&&preg_match('/^-?\d[\d.,]*$/D',trim($c[$i])))
                            $planning[]=$basis+['code'=>$code,'year'=>$year,'role'=>$role,'raw'=>$c[$i],
                                'unit'=>$role==='PAGU'?'IDR':$m[1],'indicator'=>$label,'column'=>$i+1,'state'=>'CANDIDATE'];
                }
                if($amend&&$columns===6&&preg_match('/^(?:\d(?:\.\d+)+|)$/D',$a)
                    &&$label!==''&&preg_match('/^[\d.(\-]/u',$c[2]??'')&&preg_match('/^[\d.(\-]/u',$c[3]??''))
                    $fiscal[]=$basis+['kind'=>'AMENDMENT','code'=>$a,'label'=>$label,'before'=>$c[2],
                        'after'=>$c[3],'change'=>$c[4],'percent'=>$c[5],'state'=>'CANDIDATE'];
                if(preg_match('/\b(\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4})\b/u',implode(' ',$c),$m))$accountContext=$m[1];
                if($columns>=3&&($version===1?preg_match('/^\d(?:\.\d+){5}$/D',$a):(!$amend&&!$planColumns&&preg_match('/^[456](?:\.\d+){5}$/D',$a)))&&preg_match('/^[\d.(\-]/u',$c[2]??''))
                    $fiscal[]=$basis+['kind'=>'ACCOUNT','code'=>$a,'label'=>$label,'amount'=>$c[2],'subactivity'=>$accountContext,'state'=>'CANDIDATE'];
                if($version===2&&$nom&&preg_match('/^\d$/D',$a)&&preg_match('/^\d{2}$/D',$c[1]??'')&&preg_match('/^\d{2}$/D',$c[2]??'')
                    &&(($c[3]??'')===''||preg_match('/^\d\.\d{2}$/D',$c[3]))
                    &&(($c[4]??'')===''||preg_match('/^\d{4}$/D',$c[4]))
                    &&(($c[4]??'')===''||($c[3]??'')!=='')&&trim($c[5]??'')!==''){
                    $parts=array_values(array_filter(array_slice($c,0,5),static fn($v)=>$v!==''));
                    $nomenclature[]=$basis+['code'=>implode('.',$parts),'level'=>($c[4]??'')!==''?'SUBACTIVITY':(($c[3]??'')!==''?'ACTIVITY':'PROGRAM'),
                        'label'=>$c[5],'performance'=>$c[6],'indicator'=>$c[7],'unit'=>$c[8],'state'=>'CANDIDATE'];
                }
                if($performance&&$columns===5&&preg_match('/^\d+(?:\.\d+)?$/D',$a)&&preg_match('/^\d+(?:[.,]\d+)?$/D',trim($c[4]??'')))
                    $scan[]=$basis+['code'=>$a,'indicator'=>$c[2],'unit'=>$c[3],'raw'=>$c[4],'state'=>'CANDIDATE'];
            }
            $context[$chain]=compact('planColumns','code','accountContext');
        }
        $result=['planning'=>$planning,'fiscal'=>$fiscal,'performance'=>$scan];
        if($version===2)$result['nomenclature']=$nomenclature;
        return $result+['numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
