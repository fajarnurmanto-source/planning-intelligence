<?php
declare(strict_types=1);
namespace App\Services\Pi\Development;

use InvalidArgumentException;

final class M12Integration
{
    public const VIEW_FILE = 'views/pi-m12-workspace-r3.blade.php';
    public const REVISION = 'PI_M12_WORKSPACE_R3';
    public const STEPS = [1=>'Ringkasan',2=>'Kewenangan',3=>'Perencanaan',4=>'Anggaran',5=>'Dokumen dan pengendalian',6=>'Evaluasi dan rincian'];
    public const APPS = [
        'regulatory'=>['Regulasi',2,'/api/qa-superior-r86/regulatory-lifecycle'],
        'planning'=>['Perencanaan',3,'/api/qa-superior-r88/planning-crosswalk'],
        'fiscal'=>['Fiskal',4,'/api/qa-superior-r106/annex-fiscal-review'],
        'control'=>['Pengendalian pembangunan',5,'/pi/m10-operational'],
        'evaluation'=>['Evaluasi',6,'/pi/m11-analysis'],
    ];
    public const ROLES = ['viewer','analyst','reviewer','institution_admin'];
    // Navigation labels only; not admission of geographic boundaries or data coverage.
    public const REGIONS = ['0000'=>'Indonesia','3400'=>'DI Yogyakarta','3401'=>'Kabupaten Kulon Progo','3402'=>'Kabupaten Bantul','3403'=>'Kabupaten Gunungkidul','3404'=>'Kabupaten Sleman','3471'=>'Kota Yogyakarta'];
    public static function scopeFor(string $code): string
    {
        if(!preg_match('/^[0-9]{4}$/D',$code))throw new InvalidArgumentException('Kode wilayah tidak valid.');
        return $code==='0000'?'national':(str_ends_with($code,'00')?'province':'district');
    }
    public static function resolveSelection(array $input): array
    {
        if(isset($input['region_choice'])){
            $code=$input['region_choice']==='other'?($input['region_override']??''):$input['region_choice'];
            if(!is_string($code))throw new InvalidArgumentException('Kode wilayah tidak valid.');
            $input['region']=$code;$input['scope']=self::scopeFor($code);
        }
        if(!empty($input['archive_override']))$input['archive']=$input['archive_override'];
        return self::context($input);
    }
    public static function archiveOptions(array $inventory): array
    {
        $rows=[];
        foreach($inventory['archives']??[] as $item){
            $id=$item['archive_id']??'';
            if(($item['state']??'')!=='MANIFEST_PIN_VERIFIED_BACKING_NOT_YET_CHECKED'||!is_string($id)||!preg_match('/^[A-F0-9]{64}$/D',$id)||!is_string($item['document_id']??null))continue;
            $rows[$id]=['label'=>$item['document_id'],'pages'=>$item['physical_pages']??null];
        }
        return $rows;
    }
    public static function defaultRun(int $step,array $c): string
    {
        if($step===1||$step===6)return 'analysis';
        return $c['archive']!==''?'document':'';
    }
    public static function context(array $input): array
    {
        $r=$input['region']??'3471'; $s=$input['scope']??'district'; $y=$input['year']??'2025';
        $a=$input['archive']??''; $i=$input['indicator']??'';
        if(!is_string($r)||!preg_match('/^[0-9]{4}$/D',$r)||!is_string($s)||
            !in_array($s,['district','province','national'],true)||
            ($s==='district'&&str_ends_with($r,'00'))||
            ($s==='province'&&!preg_match('/^[1-9][0-9]00$/D',$r))||
            ($s==='national'&&$r!=='0000')||
            !(is_int($y)||(is_string($y)&&preg_match('/^[0-9]{4}$/D',$y)))||
            (int)$y<1900||(int)$y>2100||!is_string($a)||
            ($a!==''&&!preg_match('/^[A-Fa-f0-9]{64}$/D',$a))||
            !is_string($i)||strlen($i)>240||!preg_match('//u',$i)||preg_match('/[\x00-\x1f\x7f]/',$i)) {
            throw new InvalidArgumentException('Konteks tidak valid.');
        }
        return ['region'=>$r,'year'=>(int)$y,'scope'=>$s,'archive'=>strtoupper($a),'indicator'=>trim($i)];
    }
    public static function contextId(array $c): string {return self::digest(self::context($c));}
    public static function digest(array $v): string {return hash('sha256',json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));}
    public static function permitted(string $role,bool $archive=false): bool {return in_array($role,$archive?['analyst','institution_admin']:self::ROLES,true);}
    public static function match(string $hay,string $needle): bool
    {
        foreach(preg_split('/\s+/u',trim($needle),-1,PREG_SPLIT_NO_EMPTY)?:[] as $word)
            if(mb_stripos($hay,$word,0,'UTF-8')===false)return false;
        return true;
    }
    public static function link(array $c,int $step=1,array $more=[]): string
    {return '/pi/m12-workspace?'.http_build_query(array_merge(self::context($c),['step'=>$step],array_intersect_key($more,array_flip(['run','query','download','task','render_check']))),'','&',PHP_QUERY_RFC3986);}
    public static function analysisLink(array $c,string $path='/pi/m11-analysis',string $task=''): string
    {
        if(!in_array($path,['/pi/m11-analysis','/pi/m10-operational'],true))throw new InvalidArgumentException('unknown route');
        $v=array_intersect_key(self::context($c),array_flip(['region','year','scope']));
        if($task!=='')$v['task']=$task;
        return $path.'?'.http_build_query($v);
    }
    public static function catalog(array $c,string $q,string $role): array
    {
        if(!self::permitted($role))return [];
        $rows=[];foreach(self::APPS as $key=>[$label,$step,$route])
            if(self::match($label.' '.$key,$q))$rows[]=['kind'=>'Halaman','label'=>$label,'url'=>self::link($c,$step)];
        foreach(['Data statistik'=>'data','Tren dan perbandingan'=>'trend','Proyeksi dan validasi'=>'forecast','Estimasi wilayah kecil SAE'=>'sae','Analisis spasial'=>'spatial','Target dan realisasi'=>'evaluation','Kajian rekomendasi'=>'recommendation','Evaluasi dampak'=>'causal','Optimasi portofolio'=>'portfolio'] as $label=>$task)
            if(self::match($label,$q))$rows[]=['kind'=>'Analisis','label'=>$label,'url'=>self::link($c,6,['run'=>'task','task'=>$task])];
        if(self::match('Narasi statistik dashboard interpretasi AI',$q))$rows[]=['kind'=>'Analisis','label'=>'Narasi dan dashboard M11','url'=>self::analysisLink($c)];
        foreach(['Kasus pembangunan dan telaah regulasi'=>'/development-case-r85.html','Anggaran dan lampiran kasus'=>'/development-case-r85.html#pi-view=anggaran','Dokumen dan ruang kerja spesialis'=>'/workspace.html','Bantuan analisis AI'=>'/ai-gateway.html'] as $label=>$url)
            if(self::match($label,$q)&&self::permitted($role,true))$rows[]=['kind'=>'Ruang spesialis (konteks asal)','label'=>$label,'url'=>$url];
        if(self::permitted($role,true)&&self::match('Arsip dokumen bukti',$q))$rows[]=['kind'=>'Arsip','label'=>'Inventaris arsip dalam tenant','url'=>'/api/document-evidence/pdf-jobs'];
        return $rows;
    }
    // Only evidence_ref produced by the existing exact-row bridge is eligible.
    public static function facts(array $a,array $c,string $q=''): array
    {
        $out=[];
        foreach($a['facts']??[] as $id=>$fact){
            $ref=$a['sources'][$id]??null;
            if(!is_string($fact)||!is_array($ref)||!in_array($ref['type']??'', ['M10_READ_MODEL_ROW','M10_TEMPORAL_ROWS'],true))continue;
            $hash=$ref['model_sha256']??$ref['file_sha256']??'';
            $rowHash=$ref['row_sha256']??$ref['rows_sha256']??'';
            if(!is_string($hash)||!is_string($rowHash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)||!preg_match('/^[a-f0-9]{64}$/D',$rowHash))continue;
            $label=($a['context'][$id]['indicator']??'').' '.$fact;
            if(($c['indicator']===''||self::match($label,$c['indicator']))&&self::match($label,$q)){
                $out[]=['id'=>$id,'fact'=>$fact,'indicator'=>$a['context'][$id]['indicator']??null,'ref'=>$ref,'binding'=>'LOCAL_ROW_REFERENCE_ONLY','url'=>self::analysisLink($c)];
            }
            if(count($out)>=50)break;
        }
        return $out;
    }
    // Only chart series whose IDs passed the existing exact evidence-reference check.
    public static function dashboard(array $a,array $facts): array
    {
        $ids=array_column($facts,'id');$out=[];
        foreach($a['charts']??[] as $chart){
            $id=$chart['id']??null;
            if(!in_array($id,$ids,true)||!isset($a['context'][$id]))continue;
            $context=$a['context'][$id];$values=$chart['values']??[];$labels=$chart['labels']??[];
            if(!is_array($values)||!is_array($labels)||count($values)!==count($labels)||count($values)<2||count($values)>3)continue;
            if(array_filter($values,fn($v)=>!is_numeric($v)||!is_finite((float)$v)))continue;
            if(array_filter($labels,fn($v)=>!is_string($v)&&!is_int($v)))continue;
            $min=min(0,...array_map('floatval',$values));$max=max(0,...array_map('floatval',$values));if($min===$max)$max=$min+1;
            $rows=[];foreach(array_values($values) as $i=>$v)$rows[]=['label'=>(string)array_values($labels)[$i],'value'=>$v];
            $out[]=['id'=>$id,'indicator'=>$context['indicator'],'unit'=>$context['unit'],'kind'=>$context['kind'],'rows'=>$rows,'min'=>$min,'max'=>$max];
            if(count($out)>=12)break;
        }
        return $out;
    }
    // Inspect actual rendered HTML, not template source; never assert live archive acceptance.
    public static function renderContract(string $html,bool $archiveEnabled,int $chartCount): array
    {
        $dom=new \DOMDocument();$prior=libxml_use_internal_errors(true);
        try{$ok=$dom->loadHTML($html,LIBXML_NONET);}finally{libxml_clear_errors();libxml_use_internal_errors($prior);}
        if(!$ok)throw new \RuntimeException('HTML parsing failed.');
        $x=new \DOMXPath($dom);
        $count=fn(string $q):int=>$x->query($q)->length;
        $checks=[
          'revision'=>$count('//*[@data-pi-revision="PI_M12_WORKSPACE_R3"]')===1,
          'named_region'=>$count('//select[@name="region_choice"]/option[@value="3471"]')===1,
          'archive_policy'=>$count('//select[@name="archive"]')===($archiveEnabled?1:0),
          'six_steps'=>$count('//nav[@id="pi-workflow"]/a')===6,
          'native_tasks'=>$count('//*[@id="pi-native-tasks"]//a[@data-task]')===9,
          'dashboard_m11'=>$count('//a[@id="pi-m11-dashboard"]')===1,
          'actual_chart_count'=>$count('//*[@id="pi-dashboard"]//*[@data-chart-id]')===$chartCount,
          'render_receipt_link'=>$count('//a[@id="pi-render-receipt"]')===1,
        ];
        foreach(array_keys(M10Operational::TASKS) as $task)$checks['task_'.$task]=$count('//*[@id="pi-native-tasks"]//a[@data-task="'.$task.'"]')===1;
        return ['status'=>in_array(false,$checks,true)?'HOLD_HTML_CONTRACT':'HTML_CONTRACT_PASS','checks'=>$checks,'chart_count'=>$chartCount,'html_sha256'=>hash('sha256',$html),'revision'=>self::REVISION];
    }
    public static function bindDocuments(array $domains,array $c): array
    {
        $pins=[]; $holds=[];$expected=self::context($c)['archive'];
        foreach($domains as $domain=>$d){
            $hash=$d['source_sha256']??null;$id=$d['archive_id']??null;$snapshot=$d['snapshot_sha256']??null;
            if(!is_array($d)||!is_string($hash)||!preg_match('/^[A-Fa-f0-9]{64}$/D',$hash)||$id!==$expected||
               !is_string($snapshot)||!preg_match('/^[A-Fa-f0-9]{64}$/D',$snapshot)){$holds[]=$domain;continue;}
            $pins[$domain]=['source_sha256'=>strtoupper($hash),'snapshot_sha256'=>strtoupper($snapshot),'archive_id'=>$id,'projection_sha256'=>self::digest($d['data']??[]),'state'=>$d['state']??'UNKNOWN','pagination'=>$d['pagination']??[]];
        }
        $identities=array_unique(array_map(fn($p)=>$p['source_sha256'].':'.$p['snapshot_sha256'],$pins));
        $ok=count($pins)===5&&!array_diff(array_keys(self::APPS),array_keys($pins))&&count($identities)===1&&!$holds&&$expected!=='';
        return ['state'=>$ok?'SHARED_VERIFIED_SOURCE_REFERENCE':'HOLD_MISSING_OR_DIFFERENT_SOURCE','pins'=>$pins,'holds'=>$holds,
            'context_id'=>self::contextId($c),'semantic_identity'=>'HOLD','region_period_admission'=>'NOT_VERIFIED_FOR_DOCUMENT','numeric_admission'=>0,'production_admission'=>'DENIED'];
    }
}
