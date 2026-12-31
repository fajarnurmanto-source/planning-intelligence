@php
use App\Services\Pi\Development\M12Integration as Core;
$names=Core::STEPS;
@endphp
<!doctype html>
<html lang="id" data-pi-revision="PI_M12_WORKSPACE_R3"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>PI · Ruang kerja terpadu</title>
<style>
:root{color-scheme:light;--ink:#183044;--muted:#526779;--paper:#f3f6f8;--accent:#176159;--line:#d5e0e5}*{box-sizing:border-box}body{margin:0;background:var(--paper);color:var(--ink);font:15px/1.55 system-ui,sans-serif}a{color:#145b78}header{background:#16384a;color:white;padding:18px 5vw;display:flex;justify-content:space-between;gap:16px;align-items:center;flex-wrap:wrap}header a{color:white;text-decoration:none}main{max-width:1200px;margin:auto;padding:24px}h1{margin:0;font-size:clamp(24px,4vw,36px)}h2{font-size:21px;margin:0 0 10px}h3{font-size:17px}p{margin:8px 0}section,.panel{background:white;border:1px solid var(--line);border-radius:12px;padding:20px;margin:16px 0}.context{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:12px;align-items:end}label{display:grid;gap:5px;font-weight:600}input,select,button{font:inherit;min-width:0;padding:10px;border:1px solid #a8bdc9;border-radius:7px;background:white;color:var(--ink);width:100%}button,.action{background:var(--accent);color:white;border:1px solid var(--accent);border-radius:7px;padding:10px 14px;text-decoration:none;display:inline-block;font-weight:600;cursor:pointer}a:focus-visible,button:focus-visible,input:focus-visible,select:focus-visible{outline:3px solid #ecab43;outline-offset:3px}.steps{display:grid;grid-template-columns:repeat(6,1fr);gap:7px}.steps a{background:white;border:1px solid var(--line);border-radius:8px;padding:12px;text-decoration:none}.steps a[aria-current]{background:#dfefeb;border-color:var(--accent);font-weight:700;color:#123e39}.actions{display:flex;flex-wrap:wrap;gap:10px;margin:14px 0}.subtle{color:var(--muted)}.hold{border-left:4px solid #c48b31;padding:9px 12px;background:#fff9ec}.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}.card{border:1px solid var(--line);padding:13px;border-radius:8px;background:white}.card a{font-weight:650}pre{white-space:pre-wrap;overflow-wrap:anywhere;max-height:380px;overflow:auto;background:#f1f5f7;padding:12px;border-radius:8px;font-size:12px}summary{cursor:pointer;font-weight:600}li{margin-bottom:6px}.search{display:flex;gap:8px;min-width:min(390px,100%)}.search button{width:auto}.search input{min-width:150px}footer{color:var(--muted);margin:20px 0} @media(max-width:760px){main{padding:14px}.steps{grid-template-columns:repeat(2,1fr)}header{padding:14px}.search{width:100%}}
.dashboard-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}.chart-row{display:grid;grid-template-columns:1fr auto;gap:4px 12px;margin:10px 0}.chart-row meter{grid-column:1/-1;width:100%;height:14px;accent-color:#176159}.dashboard-grid h3{margin:0}</style></head><body>
<header><a href="{{ Core::link($c,1) }}"><strong>Planning Intelligence</strong> · Beranda · R3</a>
<form class="search" method="get" action="/pi/m12-workspace" role="search">
@foreach($c as $k=>$val)<input type="hidden" name="{{ $k }}" value="{{ $val }}">@endforeach
<input type="hidden" name="step" value="{{ $step }}"><input type="hidden" name="run" value="search">
<input aria-label="Cari halaman, dokumen, indikator" name="query" placeholder="Cari bukti atau analisis" maxlength="120" required value="{{ $query }}"><button>Cari</button></form></header>
<main><h1>Ruang kerja perencanaan terpadu</h1><p class="subtle">Konteks yang sama untuk telaah regulasi, rencana, anggaran, pengendalian, dan evaluasi.</p>
<section><h2>Konteks pekerjaan</h2>
<form class="context" action="/pi/m12-workspace" method="get">
<input type="hidden" name="step" value="{{ $step }}">
<label>Wilayah<select name="region_choice">@foreach(Core::REGIONS as $code=>$label)<option value="{{ $code }}" @selected((string)$code===$c['region'])>{{ $label }} ({{ $code }})</option>@endforeach
<option value="other" @selected(!array_key_exists($c['region'],Core::REGIONS))>Wilayah lain (kode BPS)</option></select></label>
<label>Kode wilayah lain (opsional)<input name="region_override" pattern="[0-9]{4}" maxlength="4" value="{{ array_key_exists($c['region'],Core::REGIONS)?'':$c['region'] }}" placeholder="Isi jika wilayah lain"></label>
<label>Tahun<input name="year" type="number" min="1900" max="2100" required value="{{ $c['year'] }}"></label>
<label>Indikator (opsional)<input name="indicator" maxlength="120" value="{{ $c['indicator'] }}"></label>
@if($archiveEnabled)<label>Dokumen bukti<select name="archive"><option value="">Tanpa dokumen</option>
@foreach($archiveOptions as $id=>$doc)<option value="{{ $id }}" @selected($id===$c['archive'])>{{ $doc['label'] }} · {{ $doc['pages']??'?' }} hlm · {{ substr($id,0,8) }}</option>@endforeach
@if($c['archive']!==''&&!isset($archiveOptions[$c['archive']]))<option selected value="{{ $c['archive'] }}">ID terpilih (belum terverifikasi)</option>@endif</select></label>
<label>ID arsip lain (opsional)<input name="archive_override" maxlength="64" pattern="[A-Fa-f0-9]{64}" placeholder="ID lengkap"></label>@else<p class="subtle">Arsip: tidak tersedia untuk peran atau konfigurasi ini.</p>@endif
<button>Gunakan konteks</button></form>
<p class="subtle">Wilayah dan tahun adalah lingkup analisis, bukan pengesahan identitas dokumen. Wilayah aktif: {{ Core::REGIONS[$c['region']]??$c['region'] }} · {{ $c['year'] }}. Pilihan nama hanya untuk navigasi; kode wilayah lain tetap dapat digunakan. @if($canArchive)<a href="/api/document-evidence/pdf-jobs" target="_blank" rel="noopener">Lihat inventaris arsip</a>.@endif</p>
</section>
<nav id="pi-workflow" class="steps" aria-label="Enam langkah kerja">@foreach($names as $n=>$label)<a href="{{ Core::link($c,$n) }}" @if($step===$n) aria-current="step" @endif>{{ $n }}. {{ $label }}</a>@endforeach</nav>
@if($run==='search')
<section><h2>Hasil pencarian: {{ $query }}</h2>
@if(!$results['pages']&&!$results['archives']&&!$results['facts']&&!$results['content_search']&&empty($results['archive']['records']))<p>Tidak ada hasil dalam cakupan yang berhasil diperiksa.</p>@endif
@foreach($results['pages'] as $item)<p><a href="{{ $item['url'] }}">{{ $item['label'] }}</a> · {{ $item['kind'] }}</p>@endforeach
@foreach($results['archives'] as $item)<p><a href="{{ $item['url'] }}">{{ $item['label'] }}</a> · manifest arsip, perlu verifikasi saat dibuka</p>@endforeach
@foreach($results['content_search'] as $item)
<h3><a href="{{ $item['url'] }}">{{ $item['label'] }}</a></h3><p>{{ $item['result']['match_count']??0 }} kecocokan dalam cakupan indeks terverifikasi.</p>
@foreach(array_slice($item['result']['records']??[],0,10) as $record)<details><summary>{{ is_string($record['locator']??null)?$record['locator']:'Kutipan kandidat' }}</summary><pre>{{ json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre>
@if(is_string($record['locator']??null)&&preg_match('/pdf#page=([1-9][0-9]{0,4})/',$record['locator'],$m))<a href="{{ '/api/document-evidence/'.$item['archive_id'].'/original#page='.$m[1] }}">Buka halaman sumber</a>@endif
</details>@endforeach
@endforeach
@if($results['archive'])<h3>Isi arsip terpilih</h3><p><a href="{{ '/api/document-evidence/'.$c['archive'].'/search?'.http_build_query(['query'=>$query,'limit'=>25]) }}">Buka hasil dari mesin arsip</a></p>
@foreach(array_slice($results['archive']['records']??[],0,25) as $record)<details><summary>{{ is_string($record['locator']??null)?$record['locator']:'Kutipan kandidat' }}</summary><pre>{{ json_encode($record,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details>@endforeach
<details><summary>Cakupan dan snapshot pencarian</summary><pre>{{ json_encode(array_diff_key($results['archive'],['records'=>true]),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details>@endif
</section>
@endif
<section><h2>{{ $names[$step] }}</h2>
@switch($step)
@case(1)<p>Ringkasan statistik aktual tampil di bawah. Pilih tugas sesuai kebutuhan; tidak wajib berurutan.</p>
<div class="cards">@foreach(Core::APPS as [$label,$n,$route])<div class="card"><a href="{{ Core::link($c,$n) }}">{{ $label }}</a></div>@endforeach</div>@break
@case(2)<p>Telaah kandidat norma dan nomenklatur pada arsip sumber. Kewajiban dan keberlakuan belum diputuskan oleh PI.</p><p><a target="_blank" rel="noopener" href="/development-case-r85.html#pi-view=kewenangan">Kasus regulasi yang sudah tersedia (lingkup kasus asal)</a></p>@break
@case(3)<p>Telaah target dan nomenklatur periode terpilih. Filter tahun dan indikator diterapkan pada proyeksi perencanaan, bukan pada seluruh domain.</p>@break
@case(4)<p>Telaah kandidat rekening dan perubahan anggaran dari sumber terpilih. Tidak ada persetujuan pagu atau alokasi otomatis.</p>@if($canArchive)<p><a target="_blank" rel="noopener" href="/development-case-r85.html#pi-view=anggaran">Telaah anggaran dan lampiran pada kasus asal</a></p>@endif @break
@case(5)<p>Periksa hubungan rencana, anggaran, dan kinerja, termasuk jejak arsip.</p><div class="actions"><a class="action" target="_blank" rel="noopener" href="{{ Core::analysisLink($c,'/pi/m10-operational','evaluation') }}">Target dan realisasi</a><a target="_blank" rel="noopener" href="{{ Core::analysisLink($c,'/pi/m10-operational','trend') }}">Tren</a></div>@break
@case(6)<p>Gabungkan jejak sumber antarproyeksi dan narasi statistik yang sudah terikat. Hasil untuk telaah lanjutan, bukan rekomendasi final.</p><div class="actions"><a class="action" href="{{ Core::link($c,6,['run'=>'analysis']) }}">Susun evaluasi</a><a class="action" target="_blank" rel="noopener" href="{{ Core::analysisLink($c) }}">Dashboard dan interpretasi M11</a><a target="_blank" rel="noopener" href="{{ Core::analysisLink($c,'/pi/m10-operational','recommendation') }}">Kajian rekomendasi M10</a></div>@break
@endswitch
@if($archiveEnabled&&$c['archive']!=='')<div class="actions"><a class="action" href="{{ Core::link($c,$step,['run'=>'document']) }}">Baca bukti langkah ini</a><a href="{{ '/api/document-evidence/'.$c['archive'].'/original' }}">Dokumen sumber</a><a class="action" href="{{ Core::link($c,6,['run'=>'binding']) }}">Hubungkan lima proyeksi sumber</a></div>@elseif($archiveEnabled&&$step>1)<p class="hold">Pilih dokumen untuk membaca bukti. Tugas statistik tetap tersedia.</p>@elseif(!$archiveEnabled&&$step>1)<p class="subtle">Arsip tidak tersedia untuk peran atau konfigurasi ini; akses tidak diubah.</p>@endif
@if($step>1)<a href="{{ Core::link($c,$step-1) }}">← Langkah sebelumnya</a>@endif
@if($step<6)<a style="float:right" href="{{ Core::link($c,$step+1) }}">Langkah berikutnya →</a>@endif
</section>
<section><h2>Alat analisis spesialis</h2><p class="subtle">Tugas M10 dibaca langsung dalam ruang kerja; dashboard M11 terbuka di tab baru dengan wilayah, tahun dan tingkat. Indikator dan arsip tetap pada konteks ruang kerja. Kasus lama memiliki konteksnya sendiri.</p>
<div class="cards" id="pi-native-tasks">@foreach(\App\Services\Pi\Development\M10Operational::TASKS as $taskKey=>$label)<div class="card"><a data-task="{{ $taskKey }}" href="{{ Core::link($c,6,['run'=>'task','task'=>$taskKey]) }}">{{ $label }}</a></div>@endforeach
<div class="card"><a id="pi-m11-dashboard" target="_blank" rel="noopener" href="{{ Core::analysisLink($c) }}">Dashboard dan interpretasi M11</a></div>
<div class="card"><a target="_blank" rel="noopener" href="/workspace.html">Ruang spesialis dan pengaturan akun</a></div>@if($canArchive)<div class="card"><a target="_blank" rel="noopener" href="/ai-gateway.html">Bantuan AI (opsional)</a></div>@endif</div></section>
<section id="pi-dashboard"><h2>Dashboard statistik deskriptif</h2>
@if(!$results['charts'])<p class="subtle">Tidak ada seri statistik terikat pada hasil ini. Pilih Ringkasan atau Evaluasi untuk analisis yang tersedia.</p>@endif
<div class="dashboard-grid">@foreach($results['charts'] as $chart)
<article class="card" data-chart-id="{{ $chart['id'] }}"><h3>{{ $chart['indicator'] }}</h3><p class="subtle">{{ ['E'=>'Realisasi dan batas target','B'=>'Wilayah dan median pembanding','T'=>'Dua titik waktu; bukan proyeksi'][$chart['kind']]??'Statistik' }} · {{ $chart['unit'] }}</p>
@foreach($chart['rows'] as $row)<div class="chart-row"><span>{{ $row['label'] }}</span><strong>{{ $row['value'] }}</strong><meter min="{{ $chart['min'] }}" max="{{ $chart['max'] }}" value="{{ $row['value'] }}" aria-label="{{ $row['label'] }}: {{ $row['value'] }} {{ $chart['unit'] }}"></meter></div>@endforeach
<p class="subtle">Skala per indikator: {{ $chart['min'] }}–{{ $chart['max'] }}. <a href="#fact-{{ $chart['id'] }}">Bukti {{ $chart['id'] }}</a>.</p></article>
@endforeach</div></section>
@if($results['task'])<section><h2>{{ \App\Services\Pi\Development\M10Operational::TASKS[$results['task']['task']] }}</h2>
<p>{{ $results['task']['message'] }} · {{ $results['task']['status'] }}</p>
<p>{{ count($results['task']['rows']) }} dari {{ $results['task']['total_rows'] }} hasil · sumber {{ $results['task']['source_mode'] }}</p>
@foreach($results['task']['rows'] as $row)<details><summary>{{ is_scalar($row['indicator']??null)?$row['indicator']:(is_scalar($row['code']??null)?$row['code']:(isset($row['key'])&&is_array($row['key'])?implode(' / ',array_filter($row['key'],'is_scalar')):'Hasil analisis')) }}</summary><pre>{{ json_encode($row,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details>@endforeach
<details><summary>Batas dan rujukan mesin</summary><pre>{{ json_encode($results['task']['context'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details>
<a target="_blank" rel="noopener" href="{{ Core::analysisLink($c,'/pi/m10-operational',$results['task']['task']) }}">Hasil lengkap dari mesin M10</a></section>@endif
@if($results['narrative']||$results['facts'])<section><h2>Analisis dan bukti terikat</h2>
@foreach($results['narrative'] as $group)<h3>{{ $group['heading'] }}</h3><p>{{ $group['text'] }}</p>@endforeach
@foreach($results['facts'] as $fact)<details id="fact-{{ $fact['id'] }}"><summary>{{ $fact['fact'] }}</summary><pre>{{ json_encode($fact['ref'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre><a href="{{ $fact['url'] }}">Buka analisis lengkap</a></details>@endforeach
</section>@endif
@if($results['domains'])<section><h2>Proyeksi dokumen terverifikasi sumbernya</h2><p>Halaman kandidat dibatasi; bidang nonperencanaan tidak difilter tahun/indikator. Identitas wilayah dan kesetaraan definisi masih perlu telaah.</p>
@foreach($results['domains'] as $key=>$d)<details><summary>{{ Core::APPS[$key][0]??'Ringkasan sumber' }} · {{ $d['state']??'HOLD' }}</summary><pre>{{ json_encode(array_intersect_key($d,array_flip(['source_sha256','snapshot_sha256','pagination','data','planning_filter','semantic_verification','numeric_admission'])),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details>@endforeach
</section>@endif
@if($results['binding'])<section><h2>Hubungan bukti lintas modul</h2><p>{{ $results['binding']['state'] }}</p><p class="hold">Kesamaan hash sumber/snapshot bukan kesetaraan indikator, periode, atau validitas kesimpulan.</p><details><summary>Jejak verifikasi</summary><pre>{{ json_encode($results['binding'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre></details></section>@endif
@if($results['holds'])<section><h2>Batas hasil</h2>@foreach($results['holds'] as $hold)<p class="hold">{{ $hold }}</p>@endforeach</section>@endif
@if(in_array($run,['analysis','binding','search','document','task'],true))<a class="action" href="{{ Core::link($c,$step,array_merge(['run'=>$run,'query'=>$query,'download'=>1],$run==='task'?['task'=>$task]:[])) }}">Unduh receipt bukti (verifikasi ulang)</a>@endif
<p><a id="pi-render-receipt" class="action" href="{{ Core::link($c,$step,array_merge($run!==''?['run'=>$run]:[],['query'=>$query,'render_check'=>1],$run==='task'?['task'=>$task]:[])) }}">Unduh bukti render R3</a></p><footer>M12 masih dalam pengembangan. Status M01–M11 tidak diubah. Belum untuk keputusan produksi.</footer>
</main></body></html>
