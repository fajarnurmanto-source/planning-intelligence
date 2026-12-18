<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use PDO;
use RuntimeException;

/** Rebuildable, immutable SQLite segment indexes inside the existing private
 * PDF job. Original checkpoint bytes remain the evidence authority.
 * No server, WAL, new application database or semantic admission. */
final class UnifiedPdfPersistentCatalogue
{
    private const VERSION='PI_PERSISTENT_CATALOGUE_V1';
    private const MAX_DB=64*1024*1024;
    public static function enabled():bool{return getenv('PI_PERSISTENT_CATALOGUE')==='true';}
    private function hold():never{throw new RuntimeException('PI_PERSISTENT_CATALOGUE_HOLD');}
    private function encode(array $a):string{return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private function digest(string $path):string{return strtoupper(hash_file('sha256',$path));}
    private function directory(string $root,string $job):string
    {
        if(!preg_match('/\A[A-F0-9]{64}\z/D',$job))$this->hold();
        $dir=$root.'/.pdf-job-'.$job;
        if(!is_dir($dir)||is_link($dir))$this->hold();
        return $dir;
    }
    private function connect(string $file):PDO
    {
        $db=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA trusted_schema=OFF');
        return $db;
    }
    private function segmentPath(string $dir,array $segment):string
    {
        return $dir.'/catalogue-v1-'.$segment['start'];
    }
    private function verify(string $dir,array $snapshot,array $segment,string $prior,bool $allowRecovery=false):?array
    {
        $p=$this->segmentPath($dir,$segment);
        if(!file_exists($p)&&!is_link($p))return null;
        if(is_link($p)||!is_dir($p))$this->hold();
        $m=$p.'/manifest.json';$db=$p.'/index.sqlite';
        if(is_link($m)||is_link($db)||!is_file($m)||filesize($m)>131072||(file_exists($db)&&(!is_file($db)||filesize($db)>self::MAX_DB)))$this->hold();
        $v=json_decode(file_get_contents($m),true,64,JSON_THROW_ON_ERROR);
        if(($v['schema']??null)!==self::VERSION||($v['job_id']??null)!==$snapshot['job_id']
            ||($v['source_sha256']??null)!==$snapshot['source_sha256']||($v['segment']??null)!==$segment
            ||($v['prior_manifest_sha256']??null)!==$prior||!is_int($v['db_bytes']??null)||$v['db_bytes']<1||$v['db_bytes']>self::MAX_DB
            ||!is_string($v['db_sha256']??null)||!preg_match('/\A[A-F0-9]{64}\z/D',$v['db_sha256'])
            ||!is_int($v['fragments']??null)||$v['fragments']<0
            ||!is_array($v['context']??null)||!array_key_exists('last_table',$v)
            ||($v['numeric_admission']??null)!==0||($v['production_admission']??null)!=='DENIED'
            ||($v['semantic_verification']??null)!=='NOT_PERFORMED'
            ||!is_bool($v['fts_trigram']??null))$this->hold();
        clearstatcache(true,$db);
        $healthy=is_file($db)&&filesize($db)===$v['db_bytes']&&$this->digest($db)===$v['db_sha256'];
        if(!$healthy&&!$allowRecovery)$this->hold();
        return [$v,$this->digest($m),$db,$healthy];
    }
    /** Candidate identity alone is insufficient: the referenced retained
     * table row must exist in the same derived segment. */
    private function assertCandidateReference(array $r,array $snapshot,array $segment,\PDOStatement $lookup):array
    {
        if(($r['state']??null)!=='CANDIDATE'||!is_string($r['locator']??null)
            ||!is_int($r['page']??null)||$r['page']<$segment['start']||$r['page']>$segment['end']
            ||($r['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$r['locator'])))$this->hold();
        $lookup->execute([$r['locator']]);
        $raw=$lookup->fetchColumn();$lookup->closeCursor();
        if(!is_string($raw))$this->hold();
        $fragment=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
        if(($fragment['evidence_id']??null)!==$r['evidence_id']||($fragment['locator']??null)!==$r['locator']
            ||($fragment['kind']??null)!=='pdf_engine_table_row'||($fragment['metadata']['page']??null)!==$r['page'])
            $this->hold();
        return $fragment;
    }

    /** A literal audit against the pinned engine row, NOT the original PDF
     * geometry or a certified semantic relationship. Keep historic candidates
     * immutable; a carried code or budget attribution is never auto-approved. */
    private function planningRowReview(array $fragment,array $rows):array
    {
        $cells=$fragment['metadata']['cells']??null;
        $text=$fragment['text']??null;
        if(!is_array($cells)||!array_is_list($cells)||count($cells)>200||!is_string($text))$this->hold();
        foreach($cells as $cell)if(!is_string($cell))$this->hold();
        if(implode("\t",$cells)!==$text||strtoupper(hash('sha256',$text))!==($fragment['text_sha256']??null))$this->hold();
        $base=['schema'=>'PI_PLANNING_SOURCE_ROW_REVIEW_V1','locator'=>$fragment['locator'],'evidence_id'=>$fragment['evidence_id'],
            'page'=>$fragment['metadata']['page'],'text_sha256'=>$fragment['text_sha256'],
            'basis'=>'PINNED_ENGINE_ROW_NOT_ORIGINAL_GEOMETRY','semantic_verification'=>'NOT_PERFORMED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(strlen($text)>65536)return $base+['state'=>'ROW_SIZE_REVIEW_REQUIRED','cells'=>[],'checks'=>[]];
        // The grid repeats merged values; only anchors starting on this row
        // establish an engine-reported cell origin, never original PDF geometry.
        $anchors=$fragment['metadata']['cell_anchors']??[];
        $rowIndex=($fragment['metadata']['row']??0)-1;
        $starts=[];
        foreach($anchors as $anchor){
            if(is_array($anchor)&&($anchor['r']??null)===$rowIndex&&is_int($anchor['c']??null)
                &&$anchor['c']>=0&&$anchor['c']<count($cells)&&($anchor['text']??null)===$cells[$anchor['c']])
                $starts[$anchor['c']]=true;
        }
        $checks=[];
        foreach($rows as $r){
            $col=$r['column']??null;
            $literal=is_int($col)&&$col>=1&&$col<=count($cells)&&$cells[$col-1]===($r['raw']??null);
            $label=trim($cells[1]??'')===($r['indicator']??null);
            $code=is_string($r['code']??null)&&preg_match('/^'.preg_quote($r['code'],'/').'(?=\s|$)/u',trim($cells[0]??''))===1;
            $checks[]=['column'=>$col,'year'=>$r['year'],'role'=>$r['role'],'raw'=>$r['raw'],
                'literal_state'=>$literal?'MATCH_PINNED_ROW_CELL':'CELL_LITERAL_REVIEW_REQUIRED',
                'indicator_state'=>$label?'MATCH_PINNED_ROW_LABEL':'INDICATOR_REVIEW_REQUIRED',
                'code_state'=>$code?'CODE_LITERAL_ON_ROW':'CODE_CONTEXT_REVIEW_REQUIRED',
                'code_origin'=>$code?(isset($starts[0])?'ENGINE_ANCHOR_ON_ROW':'RECONSTRUCTED_CELL_ORIGIN_UNVERIFIED'):'CONTEXT_ONLY_ORIGIN_UNVERIFIED',
                'indicator_origin'=>$label&&isset($starts[1])?'ENGINE_ANCHOR_ON_ROW':'ORIGIN_UNVERIFIED',
                'value_origin'=>$literal&&isset($starts[$col-1])?'ENGINE_ANCHOR_ON_ROW':'ORIGIN_UNVERIFIED',
                'budget_attribution'=>'NOT_VERIFIED','semantic_relation'=>'NOT_VERIFIED'];
        }
        return $base+['state'=>'LITERAL_ROW_REVIEW_ONLY','cells'=>$cells,'checks'=>$checks];
    }

    /** Locate a bounded, earlier engine anchor within the same pinned table
     * chain. This is evidence for review, not proof of PDF geometry or scope. */
    private function codeLineage(array $fragment,array $rows,array $checks,array $snapshot,string $dir,array $segments):array
    {
        $none=['state'=>'PRIOR_CODE_ANCHOR_NOT_ESTABLISHED','reference'=>null];
        $codes=array_unique(array_column($rows,'code'));
        if(count($codes)!==1||!$checks)return $none;
        $code=reset($codes);
        if(!is_string($code)||!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$code))return $none;
        $origin=$checks[0]['code_origin'];
        $reference=static fn(array $f):array=>['locator'=>$f['locator'],'page'=>$f['metadata']['page'],
            'evidence_id'=>$f['evidence_id'],'text_sha256'=>$f['text_sha256']];
        if($origin==='ENGINE_ANCHOR_ON_ROW')return ['state'=>'CURRENT_ENGINE_ANCHOR','reference'=>$reference($fragment)];
        $m=$fragment['metadata'];
        $remaining=128;
        foreach(array_reverse($segments) as $entry){
            $segment=$entry['segment'];
            $verified=$this->verify($dir,$snapshot,$segment,$entry['prior']);
            if($verified===null)$this->hold();
            [,,$file]=$verified;
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            $current=$m['page']>=$segment['start']&&$m['page']<=$segment['end'];
            $q=$db->prepare('SELECT CASE WHEN length(CAST(payload AS BLOB))<=262144 THEN payload ELSE NULL END AS payload FROM fragments'
                .($current?' WHERE seq < (SELECT seq FROM fragments WHERE locator=?)':'')
                .' ORDER BY seq DESC LIMIT '.(int)$remaining);
            $q->execute($current?[$fragment['locator']]:[]);
            while($item=$q->fetch(PDO::FETCH_ASSOC)){
                --$remaining;
                if(!is_string($item['payload']))return $none;
                $f=json_decode($item['payload'],true,96,JSON_THROW_ON_ERROR);
                if(($f['kind']??null)==='pdf_engine_unverified_cell')return $none;
                if(($f['kind']??null)!=='pdf_engine_table_row')continue;
                $p=$f['metadata']??[];
                if(($p['chain']??null)!==($m['chain']??null))return $none;
                if($origin==='RECONSTRUCTED_CELL_ORIGIN_UNVERIFIED'&&($p['table_locator']??null)!==$m['table_locator'])return $none;
                $cells=$p['cells']??null;
                if(!is_array($cells)||!array_is_list($cells)||!is_string($f['text']??null)||implode("\t",$cells)!==$f['text']
                    ||strtoupper(hash('sha256',$f['text']))!==($f['text_sha256']??null)
                    ||!is_string($f['locator']??null)||!is_int($p['page']??null)||$p['page']<$segment['start']||$p['page']>$segment['end']
                    ||($f['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$f['locator'])))$this->hold();
                $first=trim($cells[0]??'');
                if(preg_match('/^(\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4})(?=\s|$)/u',$first,$match)){
                    if($match[1]!==$code)return $none;
                    foreach($p['cell_anchors']??[] as $anchor){
                        if(($anchor['c']??null)!==0||($anchor['r']??null)!==($p['row']??0)-1||($anchor['text']??null)!==($cells[0]??null))continue;
                        if($origin==='RECONSTRUCTED_CELL_ORIGIN_UNVERIFIED'){
                            if(!is_int($anchor['rs']??null)||$anchor['r']+$anchor['rs']<$m['row'])return $none;
                            return ['state'=>'ENGINE_MERGED_SPAN_ANCHOR_CANDIDATE','reference'=>$reference($f)];
                        }
                        return ['state'=>'PRIOR_SAME_CHAIN_ANCHOR_CANDIDATE','reference'=>$reference($f)];
                    }
                }elseif(preg_match('/^\d\.\d{2}\.\d{2}(?:\.\d\.\d{2})?(?=\s|$)/u',$first))return $none;
            }
            unset($q,$db);
            if($remaining<=0)break;
        }
        return $none;
    }

    /** Review year/role labels in the same first-five-row scope as domain
     * derivation. Follow only contiguous, same-chain tables; never combine
     * year and role from different tables to manufacture a header pair. */
    private function planningHeaderReview(array $fragment,array $rows,array $snapshot,string $dir,array $segments):array
    {
        if(!$rows)return [];
        $m=$fragment['metadata'];$page=$m['page'];$table=$m['table_locator'];
        $seenYears=[];$seenRoles=[];$years=[];$roles=[];$paired=false;
        $reference=static fn(array $f):array=>['locator'=>$f['locator'],'page'=>$f['metadata']['page'],
            'evidence_id'=>$f['evidence_id'],'text_sha256'=>$f['text_sha256']];
        $pageLimit=($snapshot['selected_scope_mode']??null)==='CONTIGUOUS_RANGE_V1'?16:8;
        for($depth=0;$depth<$pageLimit&&$page>=1;$depth++,$page--){
            $entry=null;
            foreach($segments as $candidate)if($page>=$candidate['segment']['start']&&$page<=$candidate['segment']['end']){$entry=$candidate;break;}
            if($entry===null)break;
            $verified=$this->verify($dir,$snapshot,$entry['segment'],$entry['prior']);
            if($verified===null)$this->hold();
            [,,$file]=$verified;
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            $bounded='CASE WHEN length(CAST(payload AS BLOB))<=262144 THEN payload ELSE NULL END';
            if($depth>0){
                $q=$db->prepare('SELECT '.$bounded.' FROM fragments WHERE locator LIKE ? ORDER BY seq DESC LIMIT 1');
                $q->execute(['pdf#page='.$page.'/block=%/row=1']);$raw=$q->fetchColumn();$q->closeCursor();
                if(!is_string($raw))break;
                $first=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                if(($first['kind']??null)!=='pdf_engine_table_row'||($first['metadata']['chain']??null)!==$m['chain'])break;
                $table=$first['metadata']['table_locator'];
            }
            $q=$db->prepare('SELECT '.$bounded.' FROM fragments WHERE locator=?');
            $years=[];$roles=[];$credibleYears=[];$credibleRoles=[];$incomplete=false;
            for($row=1;$row<=5;$row++){
                $locator=$table.'/row='.$row;
                $q->execute([$locator]);$raw=$q->fetchColumn();$q->closeCursor();
                if($raw===false){if($row===1)$incomplete=true;break;}
                if(!is_string($raw)){$incomplete=true;break;}
                $f=json_decode($raw,true,96,JSON_THROW_ON_ERROR);$p=$f['metadata']??[];$cells=$p['cells']??null;
                if(($f['kind']??null)!=='pdf_engine_table_row'||($f['locator']??null)!==$locator
                    ||($p['table_locator']??null)!==$table||($p['chain']??null)!==$m['chain']
                    ||($p['page']??null)!==$page||($p['row']??null)!==$row
                    ||!is_array($cells)||!array_is_list($cells)||count($cells)>200
                    ||!is_string($f['text']??null)||implode("\t",$cells)!==$f['text']
                    ||strtoupper(hash('sha256',$f['text']))!==($f['text_sha256']??null)
                    ||($f['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$locator)))$this->hold();
                // A four-digit value on a recognizable planning data row is
                // not independent evidence of a competing year header. Keep
                // the parser's literal selection, but flag it if selected.
                $headerLike=preg_match('/\([^()]*\)\s*$/u',trim($cells[1]??''))!==1
                    &&preg_match('/^\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}(?=\s|$)/u',trim($cells[0]??''))!==1;
                foreach($cells as $i=>$v){
                    if(!is_string($v))$this->hold();
                    $col=$i+1;
                    if(preg_match('/^20\d{2}$/D',trim($v))){
                        $year=(int)$v;$years[$col]=['value'=>$year,'reference'=>$reference($f),'row'=>$row,'header_like'=>$headerLike];
                        if($headerLike){$seenYears[$col][$year]=true;$credibleYears[$col]=$years[$col];}
                    }
                    $role=mb_strtolower(preg_replace('/\s+/u','',trim($v)),'UTF-8');
                    if(in_array($role,['target','pagu'],true)){
                        $role=strtoupper($role);$roles[$col]=['value'=>$role,'reference'=>$reference($f),'row'=>$row,'header_like'=>$headerLike];
                        if($headerLike){$seenRoles[$col][$role]=true;$credibleRoles[$col]=$roles[$col];}
                    }
                }
            }
            unset($q,$db);
            if($incomplete)break;
            if(array_intersect_key($years,$roles)){$paired=true;break;}
            if($table===$m['chain'])break;
        }
        $result=[];
        foreach($rows as $r){
            $col=$r['column'];$y=$paired?($years[$col]??null):null;$role=$paired?($roles[$col]??null):null;
            $state='HEADER_PAIR_NOT_ESTABLISHED';
            if($y!==null&&$role!==null){
                $conflict=!$y['header_like']||!$role['header_like']||count($seenYears[$col]??[])>1||count($seenRoles[$col]??[])>1
                    ||$y['value']!==$r['year']||$role['value']!==$r['role']
                    ||($depth===0&&max($y['row'],$role['row'])>=$m['row']);
                $state=$conflict?'HEADER_CONFLICT_REVIEW_REQUIRED':($depth===0?'MATCH_CURRENT_TABLE_HEADER_CANDIDATE':'MATCH_PRIOR_SAME_CHAIN_HEADER_CANDIDATE');
            }
            // Expose the actual derivation selection separately from the last
            // recognizable header label. Never silently rewrite the candidate.
            $hy=$paired?($credibleYears[$col]??null):null;$hr=$paired?($credibleRoles[$col]??null):null;
            // A separate, non-admitted proposal is allowed only for one
            // consistent header pair preceding the focused data row.
            $binding=['state'=>'HEADER_BINDING_REVIEW_REQUIRED','year'=>null,'role'=>null];
            if($hy!==null&&$hr!==null&&count($seenYears[$col]??[])===1&&count($seenRoles[$col]??[])===1
                &&($depth>0||max($hy['row'],$hr['row'])<$m['row'])){
                $binding=['state'=>($hy['value']===$r['year']&&$hr['value']===$r['role'])
                    ?'CONSISTENT_HEADER_PAIR_CANDIDATE':'HEADER_CORRECTION_CANDIDATE',
                    'year'=>$hy['value'],'role'=>$hr['value']];
            }
            $result[]=['column'=>$col,'year'=>$r['year'],'role'=>$r['role'],'state'=>$state,
                'year_reference'=>$hy===null?null:$hy['reference']+['value'=>$hy['value']],
                'role_reference'=>$hr===null?null:$hr['reference']+['value'=>$hr['value']],
                'selected_year_reference'=>$y===null?null:$y['reference']+['value'=>$y['value'],'header_like'=>$y['header_like']],
                'selected_role_reference'=>$role===null?null:$role['reference']+['value'=>$role['value'],'header_like'=>$role['header_like']],
                'header_binding'=>$binding,
                'basis'=>'PINNED_GRID_LABELS_NOT_ORIGINAL_GEOMETRY','semantic_relation'=>'NOT_VERIFIED'];
        }
        return $result;
    }

    /** Assemble evidence components without asserting a verified planning
     * object, hierarchy membership, monetary unit or indicator attribution. */
    private function planningObjectReview(array $fragment,array $rows,array $review,string $sourceSha):array
    {
        $base=['locator'=>$fragment['locator'],'page'=>$fragment['metadata']['page'],
            'evidence_id'=>$fragment['evidence_id'],'text_sha256'=>$fragment['text_sha256']];
        $out=[];$periodReviews=[];
        $classifier=new \App\Services\Pi\Taxonomy\AffairFirstNomenclature(resource_path('pi/affairs-nomenclature-seed-r87.json'));
        foreach($rows as $i=>$r){
            $check=$review['checks'][$i];$header=$review['header_checks'][$i];$binding=$header['header_binding'];
            $code=$r['code'];$codeRef=$review['code_lineage']['reference'];
            $label=$r['indicator'];$literalUnit=null;
            if($check['indicator_origin']==='ENGINE_ANCHOR_ON_ROW'&&preg_match('/\(([^()]+)\)\s*$/u',$label,$match))
                $literalUnit=$match[1];
            $parts=explode('.',$code);$hierarchy=null;
            if(preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',$code)){
                $hierarchy=['program_prefix'=>implode('.',array_slice($parts,0,3)),
                    'activity_prefix'=>implode('.',array_slice($parts,0,5)),
                    'subactivity_code'=>$code,'state'=>'LEXICAL_PREFIX_NOT_VERIFIED_MEMBERSHIP'];
            }
            $holds=[];
            if($codeRef===null||$hierarchy===null)$holds[]='CODE_EVIDENCE_REQUIRED';
            if($check['indicator_origin']!=='ENGINE_ANCHOR_ON_ROW')$holds[]='INDICATOR_ORIGIN_REQUIRED';
            if($check['value_origin']!=='ENGINE_ANCHOR_ON_ROW')$holds[]='VALUE_ORIGIN_REQUIRED';
            if($binding['state']==='HEADER_BINDING_REVIEW_REQUIRED')$holds[]='HEADER_EVIDENCE_REQUIRED';
            if($binding['state']==='HEADER_CORRECTION_CANDIDATE')$holds[]='HEADER_CORRECTION_REVIEW_REQUIRED';
            $unitState='UNIT_REVIEW_REQUIRED';$unitRef=null;
            if($binding['role']==='TARGET'&&$literalUnit!==null&&$literalUnit===$r['unit']){
                $unitState='INDICATOR_SUFFIX_MATCH_CANDIDATE';$unitRef=$base+['column'=>2,'literal'=>$literalUnit];
            }elseif($binding['role']==='PAGU'){
                $unitState='MONETARY_UNIT_NOT_ESTABLISHED';
                $holds[]='BUDGET_ATTRIBUTION_NOT_VERIFIED';
            }
            if($unitRef===null)$holds[]='UNIT_EVIDENCE_REQUIRED';
            $nomenclature=['state'=>'ABSTAIN_UNRESOLVED_CODE_OR_HEADER','match'=>null,'numeric_admission'=>0,'production_admission'=>'DENIED'];
            if($codeRef!==null&&$hierarchy!==null&&$binding['state']==='CONSISTENT_HEADER_PAIR_CANDIDATE'){
                $key=$code.'|'.$binding['year'];
                if(!isset($periodReviews[$key])){
                    try{$periodReviews[$key]=$classifier->reviewPlanningPeriod($code,$binding['year']);}
                    catch(RuntimeException $e){$periodReviews[$key]=['state'=>'LOCAL_REFERENCE_UNAVAILABLE','match'=>null,'numeric_admission'=>0,'production_admission'=>'DENIED'];}
                }
                $nomenclature=$periodReviews[$key];
            }
            // Definition lookup is source-and-label scoped independently
            // of target numeric admission. A suffix may be removed only
            // when the literal unit has already been anchored.
            $definitionReview=null;
            if($check['indicator_origin']==='ENGINE_ANCHOR_ON_ROW'){
                $definitionLabel=$unitRef!==null?trim(preg_replace('/\([^()]+\)\s*$/u','',$label)??''):$label;
                try{$definitionReview=$classifier->reviewPinnedIndicatorDefinition($sourceSha,$definitionLabel);}
                catch(RuntimeException $e){$definitionReview=['schema'=>'PI_PINNED_INDICATOR_DEFINITION_REVIEW_V1','state'=>'LOCAL_REFERENCE_UNAVAILABLE','matches'=>[],
                    'indicator_identity'=>'NOT_ESTABLISHED','measurement_applicability'=>'NOT_ESTABLISHED','numeric_admission'=>0,'production_admission'=>'DENIED'];}
            }
            $artifactReview=null;
            if(!$holds&&$unitRef!==null&&$binding['role']==='TARGET'){
                $indicatorText=trim(preg_replace('/\([^()]+\)\s*$/u','',$label)??'');
                try{$artifactReview=$classifier->reviewPinnedPlanningTarget($sourceSha,$base['page'],$code,$binding['year'],$indicatorText,$literalUnit,$r['raw']);}
                catch(RuntimeException $e){$artifactReview=['status'=>'LOCAL_REFERENCE_UNAVAILABLE','source_match'=>null,'comparisons'=>[],'numeric_comparison'=>'BLOCKED','production_admission'=>'DENIED'];}
            }
            $out[]=['column'=>$r['column'],'state'=>$holds?'OBJECT_COMPONENT_REVIEW_REQUIRED':'OBJECT_COMPONENT_CANDIDATE',
                'code'=>$code,'code_reference'=>$codeRef,'hierarchy'=>$hierarchy,'indicator'=>$label,
                'indicator_reference'=>$check['indicator_origin']==='ENGINE_ANCHOR_ON_ROW'?$base+['column'=>2]:null,
                'literal_indicator_unit'=>$literalUnit,'historical_unit'=>$r['unit'],'unit_state'=>$unitState,'unit_reference'=>$unitRef,
                'historical_year'=>$r['year'],'historical_role'=>$r['role'],'header_binding'=>$binding,'nomenclature_review'=>$nomenclature,'artifact_review'=>$artifactReview,'definition_review'=>$definitionReview,
                'year_reference'=>$header['year_reference'],'role_reference'=>$header['role_reference'],
                'raw'=>$r['raw'],'value_reference'=>$check['value_origin']==='ENGINE_ANCHOR_ON_ROW'?$base+['column'=>$r['column']]:null,
                'holds'=>$holds,'semantic_relation'=>'NOT_VERIFIED','cross_document_identity'=>'NOT_ESTABLISHED',
                'numeric_admission'=>0,'production_admission'=>'DENIED'];
        }
        return $out;
    }

    /** Caller holds existing per-job worker lock and tenant capacity lock.
     * At most one missing segment is derived and atomically published. */
    public function advance(string $root,string $job,array $snapshot,callable $derive,callable $reserve):array
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$last=null;$context=[];$done=0;
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior,true);
            $repair=$cached!==null&&!$cached[3];
            if($cached!==null&&!$repair){
                [$v,$prior]=$cached;$last=$v['last_table'];$context=$v['context'];$done+=$segment['end']-$segment['start']+1;continue;
            }
            $part=$derive($segment,$last,$context);
            $c=$part['catalogue'];$d=$part['domain'];
            $tmp=$dir.'/.catalogue-stage-'.bin2hex(random_bytes(12));
            // Reserve a bounded SQLite file plus its rollback journal before writes.
            $reserve(($repair?3:2)*self::MAX_DB+131072);
            if(!mkdir($tmp,0700))$this->hold();
            try{
                $file=$tmp.'/index.sqlite';$db=$this->connect($file);
                $db->exec('PRAGMA journal_mode=DELETE');
                $db->exec('PRAGMA page_size=4096');
                $db->exec('PRAGMA max_page_count=16384');
                $db->exec('CREATE TABLE fragments (seq INTEGER PRIMARY KEY, locator TEXT NOT NULL UNIQUE, folded TEXT NOT NULL, payload TEXT NOT NULL)');
                $db->exec('CREATE TABLE candidates (seq INTEGER PRIMARY KEY, kind TEXT NOT NULL, payload TEXT NOT NULL)');
                $fts=false;$safe=true;
                foreach($c['records'] as $r)if(str_contains($r['text'],"\0")){$safe=false;break;}
                try{if($safe){$db->exec("CREATE VIRTUAL TABLE fragment_fts USING fts5(folded, tokenize='trigram case_sensitive 1')");$fts=true;}}catch(\PDOException){}
                $db->beginTransaction();
                $insert=$db->prepare('INSERT INTO fragments(seq,locator,folded,payload) VALUES(?,?,?,?)');
                $fi=$fts?$db->prepare('INSERT INTO fragment_fts(rowid,folded) VALUES(?,?)'):null;
                $n=0;
                foreach($c['records'] as $r){
                    $fold=mb_strtolower($r['text'],'UTF-8');$insert->execute([++$n,$r['locator'],$fold,$this->encode($r)]);
                    if($fi)$fi->execute([$n,$fold]);
                }
                $ci=$db->prepare('INSERT INTO candidates(kind,payload) VALUES(?,?)');
                foreach($c['coverage']['tables'] as $r)$ci->execute(['TABLE',$this->encode($r)]);
                foreach($c['coverage']['table_holds']??[] as $r)$ci->execute(['TABLE_HOLD',$this->encode($r)]);
                $lookup=$db->prepare('SELECT payload FROM fragments WHERE locator=?');
                foreach(['planning','fiscal','performance','nomenclature'] as $k)
                    foreach($d[$k] as $r){
                        $this->assertCandidateReference($r,$snapshot,$segment,$lookup);
                        $ci->execute([$k,$this->encode($r)]);
                    }
                unset($lookup);
                $db->commit();
                if($db->query('PRAGMA integrity_check')->fetchColumn()!=='ok')$this->hold();
                unset($insert,$fi,$ci,$db);
                clearstatcache(true,$file);
                if(filesize($file)>self::MAX_DB)$this->hold();
                $v=['schema'=>self::VERSION,'job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],
                    'segment'=>$segment,'prior_manifest_sha256'=>$prior,'last_table'=>$last,'context'=>$context,
                    'fragments'=>$n,'fts_trigram'=>$fts,'db_bytes'=>filesize($file),'db_sha256'=>$this->digest($file),
                    'coverage'=>array_diff_key($c['coverage'],array_flip(['tables','table_holds'])),
                    'semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED'];
                $raw=$this->encode($v);
                if(strlen($raw)>131072||file_put_contents($tmp.'/manifest.json',$raw,LOCK_EX)!==strlen($raw))$this->hold();
                if(DIRECTORY_SEPARATOR!=='\\'){chmod($file,0600);chmod($tmp.'/manifest.json',0600);}
                $target=$this->segmentPath($dir,$segment);
                if($repair){
                    // Recover only when the exact original committed manifest
                    // and database digest can be reproduced. Source/manifest
                    // drift is not a repairable derived-file error.
                    $expected=$cached[0];
                    $comparison=$v;
                    if(!array_key_exists('coverage',$expected))unset($comparison['coverage']);
                    if($comparison!==$expected)$this->hold();
                    $old=$cached[2];
                    if(is_link($old)||$this->digest($target.'/manifest.json')!==$cached[1])$this->hold();
                    if(is_file($old)){
                        $quarantine=$dir.'/.catalogue-damaged-'.$segment['start'].'-'.bin2hex(random_bytes(8)).'.sqlite';
                        if(!copy($old,$quarantine)||$this->digest($old)!==$this->digest($quarantine))$this->hold();
                        if(DIRECTORY_SEPARATOR!=='\\')chmod($quarantine,0600);
                    }
                    if(!rename($file,$old))$this->hold();
                    clearstatcache(true,$old);
                    if($this->digest($old)!==$expected['db_sha256'])$this->hold();
                    return ['indexed_pages'=>$done+$segment['end']-$segment['start']+1,'new_segments'=>1,'repaired_segments'=>1,'fts_trigram'=>$fts];
                }
                if(file_exists($target)||is_link($target)||!rename($tmp,$target))$this->hold();
                return ['indexed_pages'=>$done+$segment['end']-$segment['start']+1,'new_segments'=>1,'fts_trigram'=>$fts];
            }finally{
                unset($lookup,$insert,$fi,$ci,$db);
                if(is_dir($tmp)){foreach(['index.sqlite','index.sqlite-journal','manifest.json'] as $name)
                    if(is_file($tmp.'/'.$name)&&!is_link($tmp.'/'.$name))unlink($tmp.'/'.$name);rmdir($tmp);}
            }
        }
        return ['indexed_pages'=>$done,'new_segments'=>0];
    }
    /** Compact publication pins for an already complete index. No payload
     * copy; the immutable job files remain the backing objects. */
    public function publicationPins(string $root,string $job,array $snapshot):array
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$pins=[];
        foreach($snapshot['segments'] as $segment){
            $verified=$this->verify($dir,$snapshot,$segment,$prior);
            if($verified===null)$this->hold();
            [$v,$prior]=$verified;
            if(!is_array($v['coverage']??null))$this->hold();
            $pins[]=['start'=>$segment['start'],'end'=>$segment['end'],
                'manifest_sha256'=>$prior,'db_sha256'=>$v['db_sha256'],'db_bytes'=>$v['db_bytes'],
                'fragments'=>$v['fragments']];
        }
        return $pins;
    }

    /** A legacy index without stored coverage remains usable for search,
     * but export must use the existing on-demand path until rebuilt. */
    public function canExport(string $root,string $job,array $snapshot):bool
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)return false;
            [$v,$prior]=$cached;
            if(!is_array($v['coverage']??null))return false;
        }
        return true;
    }

    /** Read immutable stored fragments/candidates, preserving their order. */
    public function exportSegments(string $root,string $job,array $snapshot,?int $selectedPage=null):\Generator
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)$this->hold();
            [$v,$prior,$file]=$cached;
            if($selectedPage!==null&&($selectedPage<$segment['start']||$selectedPage>$segment['end']))continue;
            if(!is_array($v['coverage']??null))$this->hold();
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            $records=[];$tables=[];$holds=[];
            $domain=['planning'=>[],'fiscal'=>[],'performance'=>[],'nomenclature'=>[]];
            $q=$db->query('SELECT payload FROM fragments ORDER BY seq');
            while(($raw=$q->fetchColumn())!==false){
                if(count($records)>=25000)$this->hold();
                $records[]=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
            }
            if(count($records)!==$v['fragments'])$this->hold();
            $q=$db->query('SELECT kind,payload FROM candidates ORDER BY seq');
            while($row=$q->fetch(PDO::FETCH_ASSOC)){
                $r=json_decode($row['payload'],true,96,JSON_THROW_ON_ERROR);
                if($row['kind']==='TABLE')$tables[]=$r;
                elseif($row['kind']==='TABLE_HOLD')$holds[]=$r;
                elseif(isset($domain[$row['kind']]))$domain[$row['kind']][]=$r;
                else $this->hold();
            }
            unset($q,$db);
            $coverage=$v['coverage']+['tables'=>$tables];
            if($holds)$coverage['table_holds']=$holds;
            $catalogue=['schema'=>'PI_DOCUMENT_EVIDENCE_CATALOGUE_V1','document_id'=>$snapshot['document_id'],
                'source_sha256'=>$snapshot['source_sha256'],'format'=>'pdf','fragment_count'=>count($records),
                'coverage'=>$coverage,'source_rights'=>'NOT_ASSESSED','semantic_verification'=>'NOT_PERFORMED',
                'numeric_admission'=>0,'production_admission'=>'DENIED','records'=>$records];
            (new DocumentEvidenceCatalogue)->search($catalogue,'integrity-check',1);
            yield ['segment'=>$segment,'catalogue'=>$catalogue,
                'domain'=>$domain+['numeric_admission'=>0,'production_admission'=>'DENIED']];
            unset($records,$tables,$holds,$domain,$catalogue);
        }
    }

    /** Report coverage without rebuilding or assembling the catalogue.
     * Bound the returned hold details, never suppress the total hold count. */
    public function workspaceCoverage(string $root,string $job,array $snapshot):?array
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$holds=[];$count=0;
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)return null;
            [$v,$prior,$file]=$cached;
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            $count+=(int)$db->query("SELECT count(*) FROM candidates WHERE kind='TABLE_HOLD'")->fetchColumn();
            $remaining=100-count($holds);
            if($remaining>0){
                $q=$db->query("SELECT payload FROM candidates WHERE kind='TABLE_HOLD' ORDER BY seq LIMIT ".$remaining);
                while(($raw=$q->fetchColumn())!==false){
                    $h=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                    if(!is_int($h['page']??null)||$h['page']<$segment['start']||$h['page']>$segment['end'])$this->hold();
                    $holds[]=$h;
                }
                unset($q);
            }
            unset($db);
        }
        return ['snapshot_sha256'=>strtoupper(hash('sha256',$this->encode($snapshot))),
            'table_holds'=>$holds,'table_hold_count'=>$count,'table_holds_truncated'=>$count>count($holds),
            'structural_coverage'=>$count>0?'PARTIAL_REVIEW_REQUIRED':'NOT_INDEPENDENTLY_VERIFIED'];
    }

    /** Narrative references are a distinct evidence domain, not proof of an
     * adopted artifact or an operational definition. Search verified segments
     * only and retain physical locator and content hash for every observation. */
    public function planningNarrativeReview(string $root,string $job,array $snapshot):array
    {
        $out=['schema'=>'PI_PLANNING_NARRATIVE_REVIEW_V1','source_sha256'=>$snapshot['source_sha256'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],'query_limits'=>['per_query'=>16,'records'=>32],
            'truncated'=>false,'references'=>[],'artifact_identity'=>'NOT_ESTABLISHED','legal_adoption'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $queries=[
            ['RENSTRA_REFERENCE','berpedoman pada renstra','~\bberpedoman\s+pada\s+Renstra\s+[^\r\n.;]{3,140}?\b20\d{2}\s*[-–—]\s*20\d{2}\b~iu'],
            ['RKPD_REFERENCE','berpedoman pada rkpd','~\bberpedoman\s+pada\s+RKPD\s+[^\r\n.;]{3,140}?\b20\d{2}\b~iu'],
        ];
        foreach($queries as [$kind,$query,$pattern]){
            $found=$this->search($root,$job,$snapshot,$query,16);
            if($found===null)$this->hold();
            if($found['match_count']>$found['returned_count'])$out['truncated']=true;
            foreach($found['records'] as $r){
                if(($r['kind']??null)!=='pdf_engine_text')continue;
                $text=$r['text']??null;$loc=$r['locator']??null;
                if(!is_string($text)||strlen($text)>65536||!is_string($loc)
                    ||!preg_match('~\Apdf#page=([1-9]\d*)/block=[1-9]\d*\z~D',$loc,$m)
                    ||($r['metadata']['page']??null)!==(int)$m[1]
                    ||($r['text_sha256']??null)!==strtoupper(hash('sha256',$text))
                    ||($r['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$loc)))$this->hold();
                if(PdfCoordinateEvidence::encodingSignals($text))continue;
                $normalized=trim(preg_replace('/\s+/u',' ',$text)??'');
                $n=preg_match_all($pattern,$normalized,$matches);
                if($n===false||$n>4){$out['truncated']=true;continue;}
                foreach($matches[0] as $literal){
                    if(count($out['references'])>=32){$out['truncated']=true;break;}
                    $out['references'][]=['kind'=>$kind,'literal'=>$literal,'page'=>(int)$m[1],
                        'locator'=>$loc,'evidence_id'=>$r['evidence_id'],'text_sha256'=>$r['text_sha256'],
                        'literal_sha256'=>strtoupper(hash('sha256',$literal))];
                }
            }
        }
        $out['state']=$out['references']?'LITERAL_RELATION_REVIEW_REQUIRED':'NO_SELECTED_LITERAL_RELATION';
        return $out;
    }

    /** Read only bounded pinned text fragments on physical cover pages.
     * Never use table cells, filenames, user labels or out-of-scope pages. */
    public function planningCoverReview(string $root,string $job,array $snapshot):array
    {
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);
        $observed=[];$types=[];$organizations=[];$stages=[];$periods=[];$versionWarnings=[];$truncated=false;
        $remaining=120;
        $remember=static function(array &$items,string $key,array $ref)use(&$truncated):void{
            if(isset($items[$key]))return;
            if(count($items)>=12){$truncated=true;return;}
            $items[$key]=$ref;
        };
        foreach($snapshot['segments'] as $segment){
            if($segment['start']>3)break;
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)$this->hold();
            [$v,$prior,$file]=$cached;
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            for($page=$segment['start'];$page<=min(3,$segment['end']);$page++){
                $observed[]=$page;
                $q=$db->prepare("SELECT CASE WHEN length(CAST(payload AS BLOB))<=65536 THEN payload ELSE NULL END FROM fragments WHERE locator LIKE ? ORDER BY seq LIMIT ".($remaining+1));
                $q->execute(['pdf#page='.$page.'/block=%']);
                while(($row=$q->fetch(\PDO::FETCH_NUM))!==false){
                    if($remaining--<=0){$truncated=true;break 2;}
                    if(!is_string($row[0])){$truncated=true;continue;}
                    $r=json_decode($row[0],true,96,JSON_THROW_ON_ERROR);
                    if(($r['kind']??null)!=='pdf_engine_text')continue;
                    $text=$r['text']??null;$loc=$r['locator']??null;
                    if(!is_string($text)||!is_string($loc)||!preg_match('~\Apdf#page='.$page.'/block=[1-9]\d*\z~D',$loc)
                        ||($r['metadata']['page']??null)!==$page
                        ||($r['text_sha256']??null)!==strtoupper(hash('sha256',$text))
                        ||($r['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$loc)))$this->hold();
                    if(PdfCoordinateEvidence::encodingSignals($text))continue;
                    // Exact short lines, not mentions embedded in narrative.
                    foreach(preg_split('/\R/u',$text)?:[] as $line){
                        $line=trim(preg_replace('/\h+/u',' ',$line)??'');
                        if($line===''||mb_strlen($line)>180)continue;
                        $ref=['literal'=>$line,'page'=>$page,'locator'=>$loc,'evidence_id'=>$r['evidence_id'],'text_sha256'=>$r['text_sha256']];
                        $upper=mb_strtoupper($line);
                        if(preg_match('/\A(?:RANCANGAN(?: AWAL| AKHIR)? |DRAF |DRAFT )?(RENSTRA|RENJA|RKPD|RPJMD|RPJPD|RENCANA STRATEGIS|RENCANA KERJA(?: PEMERINTAH DAERAH| PERANGKAT DAERAH)?|RENCANA PEMBANGUNAN JANGKA MENENGAH DAERAH|RENCANA PEMBANGUNAN JANGKA PANJANG DAERAH)(?=\s|$)/u',$upper,$m)){
                            $type=match($m[1]){
                                'RENCANA STRATEGIS'=>'RENSTRA','RENCANA KERJA','RENCANA KERJA PERANGKAT DAERAH'=>'RENJA',
                                'RENCANA KERJA PEMERINTAH DAERAH'=>'RKPD','RENCANA PEMBANGUNAN JANGKA MENENGAH DAERAH'=>'RPJMD',
                                'RENCANA PEMBANGUNAN JANGKA PANJANG DAERAH'=>'RPJPD',default=>$m[1]};
                            $remember($types,$type,$ref);
                            // Only an explicit year or range on a recognized title line.
                            // A period hint is not an adoption date or document version.
                            if(preg_match('/(?:^|\h)(?:TAHUN\h+)?(20\d{2})(?:\h*[-–—]\h*(20\d{2}))?\z/uD',$upper,$ym)){
                                $first=(int)$ym[1];$last=isset($ym[2])?(int)$ym[2]:$first;
                                if($last>=$first&&$last-$first<=30)$remember($periods,$first.':'.$last,$ref);
                            }
                        }
                        if(preg_match('/\A(?:DINAS|BADAN|SEKRETARIAT DAERAH|SEKRETARIAT DPRD|KECAMATAN|KEMANTREN|INSPEKTORAT)(?: [\p{L}][\p{L} .,&()-]{1,130})\z/u',$upper))
                            $remember($organizations,$upper,$ref);
                        // A placeholder is positive evidence of an unfilled field,
                        // not proof that an artifact has no separate adoption instrument.
                        if(preg_match('/\A[\p{L}][\p{L} .-]{1,60},\h*[.\x{2026}]{2,}\h*20\d{2}\z/uD',$line))
                            $remember($versionWarnings,'UNFILLED_PREFACE_DATE',$ref);
                        if(preg_match('/\bNOMOR\h*[.\x{2026}]{2,}\h*TAHUN\h*20\d{2}\b/u',$upper))
                            $remember($versionWarnings,'UNFILLED_REGULATION_NUMBER',$ref);
                        if(preg_match('/\A(RANCANGAN AWAL|RANCANGAN AKHIR|RANCANGAN|DRAF|DRAFT)(?=\s|$)/u',$upper,$m))
                            $remember($stages,$m[1],$ref);
                    }
                }
                unset($q);
            }
            unset($q,$db);
            if($remaining<0)break;
        }
        $pack=static fn(array $a):array=>['state'=>count($a)===1?'UNIQUE_LITERAL_HINT':(count($a)>1?'MULTIPLE_LITERAL_HINTS':'NO_LITERAL_HINT'),
            'candidates'=>array_map(static fn($key,$ref)=>['label'=>$key,'reference'=>$ref],array_keys($a),array_values($a))];
        return ['schema'=>'PI_PLANNING_COVER_REVIEW_V1','source_sha256'=>$snapshot['source_sha256'],
            'observed_cover_pages'=>$observed,'truncated'=>$truncated,'document_type'=>$pack($types),'organization_label'=>$pack($organizations),
            'stage_label'=>$pack($stages),'title_period_hint'=>$pack($periods),'version_warning_review'=>$pack($versionWarnings),'identity'=>'NOT_ESTABLISHED','legal_adoption'=>'NOT_ASSESSED',
            'numeric_admission'=>0,'production_admission'=>'DENIED'];
    }

    /** Bounded candidate-domain feed for existing workspaces. No full
     * catalogue assembly and no admission of values. */
    /** Review a pinned split-code row even when legacy derivation has no
     * candidate. This is diagnostic only and never rewrites the index. */
    private function splitTargetReview(array $rows,string $locator):array
    {
        $out=['schema'=>'PI_SPLIT_TARGET_REVIEW_V1','state'=>'HOLD_SOURCE_ROW',
            'header'=>null,'header_lineage'=>null,'value'=>null,'code'=>null,'numeric_admission'=>0,'production_admission'=>'DENIED'];
        $target=null;
        foreach($rows as $i=>$f)if($f['locator']===$locator){$target=$i;break;}
        if($target===null)return $out;
        $f=$rows[$target];$m=$f['metadata'];$cells=$m['cells'];
        if(count($cells)!==21||trim($cells[7])==='')return $out;
        $ref=static fn(array $r,int $c):array=>['locator'=>$r['locator'],'evidence_id'=>$r['evidence_id'],
            'text_sha256'=>$r['text_sha256'],'column'=>$c+1,'literal'=>$r['metadata']['cells'][$c]];
        $anchor=static function(array $r,int $c):bool{
            foreach($r['metadata']['cell_anchors']??[] as $a)
                if(($a['r']??null)===$r['metadata']['row']-1&&($a['c']??null)===$c
                    &&($a['text']??null)===$r['metadata']['cells'][$c])return true;
            return false;
        };
        $headers=[];$headerRows=[];
        for($i=0;$i<$target;$i++){
            $r=$rows[$i];$p=$r['metadata'];$c=$p['cells'];
            if($p['chain']!==$m['chain']||count($c)!==21)continue;
            if($p['row']>5||array_slice($c,1,5)!==array_fill(0,5,'Kode'))continue;
            if(preg_match('/\ATarget (20\d{2})\z/D',$c[11],$match))
                {$headers[$match[1]]=$ref($r,11);$headerRows[$match[1]]=$i;}
        }
        if(count($headers)!==1){$out['state']='HOLD_HEADER';return $out;}
        $year=(int)array_key_first($headers);
        $out['header']=reset($headers)+['year'=>$year,'role'=>'TARGET'];
        // A header observed earlier in this exact contiguous table chain
        // is a separate source reference, not a copied cell or inferred year.
        $headerIndex=reset($headerRows);$headerPage=$rows[$headerIndex]['metadata']['page'];
        $pages=[];$tableLocators=[];
        for($i=$headerIndex;$i<=$target;$i++){
            $p=$rows[$i]['metadata'];
            if($p['chain']!==$m['chain']||count($p['cells'])!==21){
                $out['state']='HOLD_HEADER_CHAIN_BOUNDARY';return $out;
            }
            if(!preg_match('~\A(pdf#page=([1-9]\d*)/block=[1-9]\d*)/row=([1-9]\d*)\z~D',$rows[$i]['locator'],$loc)
                ||(int)$loc[2]!==$p['page']||(int)$loc[3]!==$p['row']
                ||(isset($p['table_locator'])&&$p['table_locator']!==$loc[1])){
                $out['state']='HOLD_HEADER_CHAIN_BOUNDARY';return $out;
            }
            $pages[$p['page']]=true;$tableLocators[$loc[1]]=true;
        }
        if(array_keys($pages)!==range($headerPage,$m['page'])){
            $out['state']='HOLD_HEADER_CHAIN_BOUNDARY';return $out;
        }
        $out['header_lineage']=['state'=>$headerPage===$m['page']?'SAME_PAGE_HEADER_REFERENCE':'CONTIGUOUS_CHAIN_HEADER_REFERENCE_REVIEW_REQUIRED',
            'header_locator'=>$out['header']['locator'],'target_locator'=>$locator,'chain'=>$m['chain'],
            'observed_pages'=>array_keys($pages),'table_locators'=>array_keys($tableLocators),
            'header_inherited_as_fact'=>false,'semantic_binding'=>'NOT_ESTABLISHED'];
        if(!preg_match('/\A(\d+(?:[.,]\d+)*)\s+([\p{L}][\p{L} ]{0,39})\z/uD',$cells[11],$match)){
            $out['state']='HOLD_LITERAL_TARGET_UNIT';return $out;
        }
        $out['value']=$ref($f,11)+['raw'=>$match[1],'unit'=>$match[2],
            'indicator'=>$ref($f,7),'value_anchor'=>$anchor($f,11),'indicator_anchor'=>$anchor($f,7)];
        $out['state']='HOLD_CODE_LINEAGE';
        // Stop at the first nonempty code region. Partial or ambiguous
        // hierarchy boundaries must never inherit an older subactivity.
        for($i=$target;$i>=0;$i--){
            $r=$rows[$i];$p=$r['metadata'];$c=$p['cells'];
            if($p['chain']!==$m['chain']||count($c)!==21)break;
            $parts=array_map('trim',array_slice($c,1,5));
            if(!array_filter($parts,static fn($v)=>$v!==''))continue;
            if(!preg_match('/\A\d\.\d{2}\.\d{2}\.\d\.\d{2}\.\d{4}\z/D',implode('.',$parts)))break;
            $pins=[];for($j=1;$j<=5;$j++){
                if(!$anchor($r,$j))break 2;
                $pins[]=$ref($r,$j);
            }
            $out['code']=['literal'=>implode('.',$parts),'references'=>$pins];
            $out['state']='SPLIT_CODE_TARGET_COMPONENT_REVIEW_REQUIRED';break;
        }
        return $out;
    }

    private function splitTargetRows(array $snapshot,string $dir,array $segments,?string $locator=null):?array
    {
        if(($snapshot['selected_scope_mode']??null)!=='CONTIGUOUS_RANGE_V1'||!($snapshot['complete_selected_scope']??false))return null;
        $rows=[];$previousPage=null;
        foreach($segments as $entry){
            $segment=$entry['segment'];$verified=$this->verify($dir,$snapshot,$segment,$entry['prior']);
            if($verified===null)$this->hold();
            [,,$file]=$verified;$db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            $q=$db->query("SELECT CASE WHEN length(CAST(payload AS BLOB))<=262144 THEN payload ELSE NULL END FROM fragments ORDER BY seq");
            while(($raw=$q->fetch(PDO::FETCH_NUM))!==false){
                if(!is_string($raw[0])||count($rows)>=512)return null;
                $f=json_decode($raw[0],true,96,JSON_THROW_ON_ERROR);
                if(($f['kind']??null)==='pdf_engine_unverified_cell')return null;
                if(($f['kind']??null)!=='pdf_engine_table_row')continue;
                $m=$f['metadata']??[];$c=$m['cells']??null;
                if(!is_array($c)||!array_is_list($c)||!is_int($m['page']??null)||!is_int($m['row']??null)
                    ||!is_string($m['chain']??null)||!is_string($f['locator']??null)||!is_string($f['text']??null)
                    ||$m['page']<$segment['start']||$m['page']>$segment['end']
                    ||count(array_filter($c,'is_string'))!==count($c)||implode("\t",$c)!==$f['text']
                    ||strtoupper(hash('sha256',$f['text']))!==($f['text_sha256']??null)
                    ||($f['evidence_id']??null)!==strtoupper(hash('sha256',$snapshot['source_sha256']."\0".$f['locator'])))$this->hold();
                if($previousPage!==null&&($m['page']<$previousPage||$m['page']>$previousPage+1))return null;
                $previousPage=$m['page'];$rows[]=$f;
                if($f['locator']===$locator)return $rows;
            }
            unset($q,$db);
        }
        return $locator===null?$rows:null;
    }

    private function reviewUnindexedSplitTarget(array $snapshot,string $dir,array $segments,string $locator):?array
    {
        $rows=$this->splitTargetRows($snapshot,$dir,$segments,$locator);
        return $rows===null?null:$this->splitTargetReview($rows,$locator);
    }

    /** Bounded discovery across a complete selected interval, not a complete
     * document. Any plausible unresolved row prevents a unique result. */
    public function discoverSplitTarget(string $root,string $job,array $snapshot,string $code,int $year,string $indicator,string $unit):array
    {
        $result=['state'=>'HOLD_SPLIT_DISCOVERY_SCOPE','locator'=>null,'rows_examined'=>0,'matches'=>0,'unresolved'=>0,
            'scope'=>'COMPLETE_CONTIGUOUS_SELECTED_INTERVAL_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED'];
        if(($snapshot['selected_scope_mode']??null)!=='CONTIGUOUS_RANGE_V1'||!($snapshot['complete_selected_scope']??false))return $result;
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$segments=[];
        foreach($snapshot['segments'] as $segment){
            if(count($segments)>=8)return $result;
            $verified=$this->verify($dir,$snapshot,$segment,$prior);
            if($verified===null)$this->hold();
            $segments[]=['segment'=>$segment,'prior'=>$prior];[, $prior]=$verified;
        }
        $rows=$this->splitTargetRows($snapshot,$dir,$segments);
        if($rows===null||!$rows)return $result;
        return $this->matchSplitTargetRows($rows,$code,$year,$indicator,$unit,$result);
    }

    private function matchSplitTargetRows(array $rows,string $code,int $year,string $indicator,string $unit,array $result):array
    {
        $result['rows_examined']=count($rows);
        $normalize=static fn(string $v):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$v)??''));
        $label=$normalize($indicator);$matches=[];
        foreach($rows as $f){
            $cells=$f['metadata']['cells'];
            if(count($cells)!==21){
                // Unknown table layout cannot establish uniqueness.
                $result['unresolved']++;continue;
            }
            if($normalize($cells[7])!==$label)continue;
            $review=$this->splitTargetReview($rows,$f['locator']);
            if(($review['state']??null)!=='SPLIT_CODE_TARGET_COMPONENT_REVIEW_REQUIRED'
                ||!($review['value']['value_anchor']??false)||!($review['value']['indicator_anchor']??false)){
                $result['unresolved']++;continue;
            }
            if($review['code']['literal']!==$code||$review['header']['year']!==$year||$review['value']['unit']!==$unit)continue;
            $matches[]=$f['locator'];
        }
        $result['matches']=count($matches);
        if($result['unresolved']>0){$result['state']='HOLD_SPLIT_DISCOVERY_UNRESOLVED';return $result;}
        if(count($matches)!==1){$result['state']=$matches?'HOLD_SPLIT_DISCOVERY_AMBIGUOUS':'NO_SPLIT_LITERAL_MATCH';return $result;}
        $result['state']='UNIQUE_SELECTED_INTERVAL_LITERAL_CANDIDATE';$result['locator']=$matches[0];
        return $result;
    }

    public function domainCandidates(string $root,string $job,array $snapshot,string $domain,int $offset=0,int $limit=25,array $planningFilter=[]):?array
    {
        if(!in_array($domain,['planning','fiscal','performance','nomenclature'],true)||$offset<0||$offset>10000000||$limit<1||$limit>100)$this->hold();
        if($planningFilter&&($domain!=='planning'||array_diff(array_keys($planningFilter),['code','year','role','indicator','locator'])))$this->hold();
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$count=0;$records=[];$skip=$offset;$focusedFragment=null;$lineageSegments=[];
        $focusPage=isset($planningFilter['locator'])&&preg_match('/^pdf#page=(\d+)\//',$planningFilter['locator'],$fm)?(int)$fm[1]:null;
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)return null;
            if($focusPage!==null&&$segment['start']<=$focusPage){
                $lineageSegments[]=['segment'=>$segment,'prior'=>$prior];
                if(count($lineageSegments)>8)array_shift($lineageSegments);
            }
            [$v,$prior,$file]=$cached;
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            if($planningFilter){
                // Existing immutable SQLite payloads; no schema or archive rebuild.
                // Stream one candidate at a time, count across all verified segments.
                $q=$db->prepare('SELECT payload FROM candidates WHERE kind=? ORDER BY seq');$q->execute([$domain]);
                $lookup=$db->prepare('SELECT payload FROM fragments WHERE locator=?');
                while(($raw=$q->fetchColumn())!==false){
                    $r=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                    $matches=true;
                    foreach($planningFilter as $key=>$value){
                        if($key==='indicator')$matches=is_string($r[$key]??null)&&mb_stripos($r[$key],$value,0,'UTF-8')!==false;
                        else $matches=($r[$key]??null)===$value;
                        if(!$matches)break;
                    }
                    if(!$matches)continue;
                    $fragment=$this->assertCandidateReference($r,$snapshot,$segment,$lookup);
                    if(isset($planningFilter['locator'])){
                        if($focusedFragment!==null&&$focusedFragment!==$fragment)$this->hold();
                        $focusedFragment=$fragment;
                    }
                    $count++;
                    if($skip>0){$skip--;continue;}
                    if(count($records)<$limit)$records[]=$r;
                }
                unset($lookup,$q,$db);continue;
            }
            $q=$db->prepare('SELECT count(*) FROM candidates WHERE kind=?');$q->execute([$domain]);$n=(int)$q->fetchColumn();$count+=$n;
            if($skip>=$n){$skip-=$n;unset($q,$db);continue;}
            $remaining=$limit-count($records);
            if($remaining>0){
                $q=$db->prepare('SELECT payload FROM candidates WHERE kind=? ORDER BY seq LIMIT '.(int)$remaining.' OFFSET '.(int)$skip);
                $q->execute([$domain]);
                $lookup=$db->prepare('SELECT payload FROM fragments WHERE locator=?');
                while(($raw=$q->fetchColumn())!==false){
                    $r=json_decode($raw,true,96,JSON_THROW_ON_ERROR);
                    $this->assertCandidateReference($r,$snapshot,$segment,$lookup);
                    $records[]=$r;
                }
            }
            $skip=0;unset($lookup,$q,$db);
        }
        $review=$focusedFragment!==null?$this->planningRowReview($focusedFragment,$records):null;
        if($review!==null&&$review['state']==='LITERAL_ROW_REVIEW_ONLY'){
            $review['code_lineage']=$this->codeLineage($focusedFragment,$records,$review['checks'],$snapshot,$dir,$lineageSegments);
            $review['header_checks']=$this->planningHeaderReview($focusedFragment,$records,$snapshot,$dir,$lineageSegments);
            $review['object_checks']=$this->planningObjectReview($focusedFragment,$records,$review,$snapshot['source_sha256']);
        }
        $splitReview=$count===0&&$domain==='planning'&&array_keys($planningFilter)===['locator']&&$offset===0
            ?$this->reviewUnindexedSplitTarget($snapshot,$dir,$lineageSegments,$planningFilter['locator']):null;
        return ['schema'=>'PI_PERSISTENT_DOMAIN_CANDIDATES_V1','job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],
            'snapshot_sha256'=>strtoupper(hash('sha256',$this->encode($snapshot))),
            'domain'=>$domain,'completed_pages'=>$snapshot['completed_pages'],'physical_pages'=>$snapshot['physical_pages'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],'match_count'=>$count,'offset'=>$offset,
            'returned_count'=>count($records),'next_offset'=>$offset+count($records)<$count?$offset+count($records):null,
            'records'=>$records,'semantic_verification'=>'NOT_PERFORMED','numeric_admission'=>0,'production_admission'=>'DENIED']
            +($review!==null?['source_row_review'=>$review]:[])
            +($splitReview!==null?['split_target_review'=>$splitReview]:[])
            +array_intersect_key($snapshot,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope','selected_scope_mode']));
    }

    /** Read a complete pinned prefix only. A missing index falls back to
     * existing derivation; inconsistent retained bytes must fail closed. */
    public function search(string $root,string $job,array $snapshot,string $query,int $limit):?array
    {
        $terms=preg_split('/\s+/u',trim(mb_strtolower($query,'UTF-8')),-1,PREG_SPLIT_NO_EMPTY);
        if(strlen($query)>256||!$terms||count($terms)>12||$limit<1||$limit>100)$this->hold();
        $dir=$this->directory($root,$job);$prior=str_repeat('0',64);$count=0;$fragments=0;$matches=[];$ftsSegments=0;
        foreach($snapshot['segments'] as $segment){
            $cached=$this->verify($dir,$snapshot,$segment,$prior);
            if($cached===null)return null;
            [$v,$prior,$file]=$cached;$fragments+=$v['fragments'];
            $db=$this->connect($file);$db->exec('PRAGMA query_only=ON');
            // Trigram only for ASCII alphanumeric terms >=3. All terms are
            // then verified by exact literal instr on PHP-folded text.
            $eligible=array_values(array_filter($terms,static fn($t)=>preg_match('/\A[a-z0-9]{3,}\z/D',$t)));
            $where=implode(' AND ',array_fill(0,count($terms),'instr(f.folded, ?) > 0'));
            $params=$terms;$from='fragments f';
            if($v['fts_trigram']&&$eligible){
                $from.=' JOIN fragment_fts ON fragment_fts.rowid=f.seq';
                $where.=' AND fragment_fts MATCH ?';
                $params[]=implode(' AND ',array_map(static fn($t)=>'"'.$t.'"',$eligible));$ftsSegments++;
            }
            $q=$db->prepare('SELECT count(*) FROM '.$from.' WHERE '.$where);$q->execute($params);$count+=(int)$q->fetchColumn();
            $remaining=$limit-count($matches);
            if($remaining>0){
                $q=$db->prepare('SELECT f.payload FROM '.$from.' WHERE '.$where.' ORDER BY f.seq LIMIT '.(int)$remaining);
                $q->execute($params);
                while(($raw=$q->fetchColumn())!==false)$matches[]=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            }
            unset($q,$db);
        }
        return ['schema'=>'PI_SEGMENTED_CATALOGUE_SEARCH_V1','job_id'=>$job,'source_sha256'=>$snapshot['source_sha256'],
            'completed_pages'=>$snapshot['completed_pages'],'physical_pages'=>$snapshot['physical_pages'],
            'complete_document_scope'=>$snapshot['complete_document_scope'],'fragment_count'=>$fragments,'match_count'=>$count,
            'returned_count'=>count($matches),'records'=>$matches,'method'=>'LITERAL_ALL_TERMS',
            'index_basis'=>'VERIFIED_PERSISTENT_SEGMENTS','fts_segments'=>$ftsSegments,
            'coverage'=>'COMMITTED_PREFIX_CANDIDATES_ONLY','numeric_admission'=>0,'production_admission'=>'DENIED']+array_intersect_key($snapshot,array_flip(['selected_pages','target_pages','observed_pages','complete_selected_scope','selected_scope_mode']));
    }
}
