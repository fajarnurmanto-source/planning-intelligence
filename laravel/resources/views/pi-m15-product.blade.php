
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Planning Intelligence · Ruang kerja perencanaan</title><link rel="stylesheet" href="/pi-product/product.css?r=fe08-1"><script defer src="/pi-product/product.js?r=fe08-1"></script><script defer src="/pi-product/integration.js?r=fe08-1"></script></head>
<body class="pi-design" data-design-system="fe03" data-work="{{ $work }}" data-study="{{ $study }}" data-can-draft="<?= $canDraft&&$work!=='shared'?'1':'0' ?>" data-region="{{ $context['region'] }}" data-year="{{ $context['year'] }}" data-scope="{{ $context['scope'] }}" data-area="{{ $area }}" data-section="{{ $section }}" data-mode="{{ $mode }}">
@php
$nav=['home'=>'Beranda','workspace'=>'Ruang kerja','evidence'=>'Data dan bukti','analysis'=>'Analisis pembangunan','evaluation'=>'Evaluasi perencanaan','recommendation'=>'Rekomendasi','report'=>'Laporan'];
$steps=['workspace'=>['Tentukan konteks','Tetapkan wilayah dan periode kajian.'],'evidence'=>['Kenali kondisi','Temukan fakta dan dokumen sumber.'],'analysis'=>['Pahami masalah','Pelajari tren, ketimpangan dan risiko.'],'evaluation'=>['Evaluasi rencana','Periksa target, program dan anggaran.'],'recommendation'=>['Rumuskan tindak lanjut','Telaah pilihan berdasarkan bukti.'],'report'=>['Susun hasil kajian','Tinjau sumber dan siapkan bahan laporan.']];
$shared=$work==='shared';
$planner=$work==='planner';
if($planner){
 $steps=['workspace'=>['Tentukan arah kajian','Tetapkan wilayah, periode dan pertanyaan.'],'evidence'=>['Kenali kondisi','Cari bukti keadaan daerah.'],'analysis'=>['Rumuskan masalah','Telusuri tren dan masalah yang perlu dijawab.'],'evaluation'=>['Susun hubungan kinerja','Petakan indikator, intervensi, manfaat dan pendanaan.'],'recommendation'=>['Bandingkan intervensi','Telaah alternatif dan bukti yang mendasarinya.'],'report'=>['Susun rancangan','Rangkum bahan rancangan dan batasnya.']];
 $nav['evaluation']='Kinerja dan anggaran';$nav['recommendation']='Alternatif intervensi';$nav['report']='Rancangan kajian';
}elseif(!$shared){
 $steps=['workspace'=>['Tentukan lingkup telaah','Tetapkan wilayah, periode dan objek kajian.'],'evidence'=>['Himpun bukti','Telusuri dokumen dan data.'],'analysis'=>['Telaah kondisi','Periksa tren dan kesetaraan indikator.'],'evaluation'=>['Periksa koherensi dan kinerja','Bandingkan target, hasil dan hubungan anggaran.'],'recommendation'=>['Rumuskan temuan','Catat kesenjangan dan tindak lanjut.'],'report'=>['Susun bahan telaah','Tinjau bukti dan catatan; bukan temuan resmi.']];
 $nav['evaluation']='Evaluasi dan koherensi';$nav['recommendation']='Temuan dan tindak lanjut';
}
if(!$shared){
 unset($nav['evidence'],$nav['analysis']);
 $nav['workspace']=$planner?'Kajian perencanaan':'Kajian penelaahan';
 $nav['home']=$planner?'Beranda Perencana':'Beranda Auditor';
}
if($shared){
 $nav=['home'=>'Dashboard','workspace'=>'Wilayah dan periode','evidence'=>'Data dan dokumen','analysis'=>'Analisis pembangunan','evaluation'=>'Kinerja dan anggaran'];
 $steps['workspace']=['Wilayah dan periode','Pilih lokasi dan periode untuk seluruh platform.'];
 $steps['evaluation']=['Kinerja dan anggaran','Telaah target dan realisasi yang tersedia serta rujukan anggaran.'];
}
$base=['region'=>$context['region'],'year'=>$context['year'],'mode'=>$mode,'work'=>$work];
$contextBase=$base;
if($study!=='')$base['study']=$study;
$workUrl=fn($w,$stage=null)=>'/pi/planning?'.http_build_query(array_replace($contextBase,['work'=>$w,'area'=>$stage===null?'home':'workspace','section'=>$stage??'home']));
$dashboardUrl=$workUrl('shared');
$contextUrl='/pi/planning?'.http_build_query(array_replace($contextBase,['work'=>'shared','area'=>'workspace','section'=>'workspace']));
$globalUrl=fn($id)=>'/pi/planning?'.http_build_query($base+['area'=>$id,'section'=>$id]);
$stageUrl=fn($id)=>'/pi/planning?'.http_build_query($base+['area'=>'workspace','section'=>$id]);
$inKajian=!$shared&&$area==='workspace';
$currentUrl=fn($m)=>'/pi/planning?'.http_build_query(array_replace($base,['area'=>$area,'section'=>$section,'mode'=>$m]));
$legacy=['region'=>$context['region'],'year'=>$context['year'],'scope'=>$context['scope']];
$w='/pi/m12-workspace?'.http_build_query($legacy);
$analysis='/pi/m11-analysis?'.http_build_query($legacy);
$regionName=$regions[$context['region']]??'Wilayah belum terpetakan dalam katalog';
@endphp
<a class="skip" href="#main">Ke isi utama</a>
<div class="app-shell"><aside class="rail" aria-label="Panel aplikasi"><div class="rail-head"><a class="brand" href="{{ $dashboardUrl }}"><span class="mark">PI</span><span>Planning<br>Intelligence</span></a><button type="button" class="nav-toggle" id="pi-nav-toggle" aria-controls="pi-global-nav" aria-expanded="true" hidden>Menu <span aria-hidden="true">☰</span></button></div>
<div class="rail-menu" id="pi-global-nav"><div class="rail-label">{{ $shared?'Platform bersama':($planner?'Ruang Perencana':'Ruang Auditor') }}</div>
@if(!$shared)<a class="back-dashboard" href="{{ $dashboardUrl }}">← Dashboard utama</a>@endif
<nav aria-label="Navigasi utama">
@foreach($nav as $id=>$label)

<a class="nav-link" href="{{ $globalUrl($id) }}" @if($area===$id) aria-current="page" @endif><span class="nav-dot" aria-hidden="true"><?= ['home'=>'⌂','workspace'=>'▤','evidence'=>'▥','analysis'=>'↗','evaluation'=>'◎','recommendation'=>'◇','report'=>'▧'][$id] ?></span>{{ $label }}</a>
@endforeach
</nav>@if($shared)<div class="rail-label workspace-label">Ruang kerja</div><div class="workspace-links"><a href="{{ $workUrl('planner') }}">Perencana <span aria-hidden="true">→</span></a><a href="{{ $workUrl('auditor') }}">Auditor <span aria-hidden="true">→</span></a></div>@endif<div class="rail-foot">
@if($canReview)<a target="_blank" rel="noopener" href="/ai-decision.html">Penelaahan hasil <span aria-hidden="true">↗</span></a>@endif
@if($canAdmin)<a target="_blank" rel="noopener" href="/ai-settings.html">Pengaturan layanan <span aria-hidden="true">↗</span></a>@endif
</div></div></aside>
<div class="body"><header class="topbar"><div class="breadcrumb"><strong>{{ $shared?$nav[$area]:($planner?'Perencana':'Auditor').' · '.$nav[$area] }}</strong>@if($inKajian)<span class="sep">/</span><span>{{ $steps[$section][0] }}</span>@endif</div><div class="top-right">@if($inKajian)<a href="{{ $currentUrl($mode==='guided'?'professional':'guided') }}">{{ $mode==='guided'?'Mode profesional':'Mode terpandu' }}</a>@endif<span class="local"><i aria-hidden="true"></i> Ruang kerja lokal</span></div></header>
<main id="main" tabindex="-1"><div class="context-bar"><div><span>Wilayah aktif</span><strong>{{ $regionName }}</strong></div><div><span>Periode</span><strong>{{ $context['year'] }}</strong></div>@if($study!=='')<div><span>Kajian aktif</span><strong>{{ $studyTitle }}</strong></div><a class="quiet" href="{{ $workUrl($work) }}">Ganti kajian</a>@else<a class="quiet" href="{{ $shared?$contextUrl:$stageUrl('workspace') }}">Ubah konteks</a>@endif</div>
@if($section==='home')
<section class="overview"><div><p class="eyebrow">IKHTISAR WILAYAH</p><h1>{{ $shared?'Ikhtisar pembangunan daerah':($planner?'Perencanaan pembangunan':'Telaah pembangunan') }}</h1><p id="pulse" role="status">{{ $shared?($canWorkspace?'Menyiapkan data wilayah…':'Pilih pekerjaan sesuai hak akses Anda.'):($planner?'Susun bahan rencana berdasarkan konteks dan bukti yang tersedia.':'Telaah rencana, kinerja dan dasar bukti dalam konteks yang dipilih.') }}</p></div>@if(!$shared)<a class="primary" href="{{ $stageUrl('workspace') }}">{{ $planner?'Mulai perencanaan':'Mulai penelaahan' }} →</a>@endif</section>
@if(!$shared&&$canDraft)<section class="panel study-panel" id="study-panel">
<div class="section-heading"><div><h2>Kajian saya</h2><p>Setiap kajian menyimpan konteks dan catatan tersendiri, sekalipun wilayah dan tahunnya sama.</p></div><a class="quiet" href="{{ $contextUrl }}">Pilih wilayah dan periode →</a></div>
<form id="study-create" class="form-grid"><label>Nama kajian<input id="study-title" maxlength="60" required placeholder="Misalnya: penurunan kemiskinan"></label><button class="primary" id="study-create-button" disabled>Buat kajian</button></form>
<p class="hint" id="study-status" role="status">Memuat kajian pribadi…</p><div class="study-list" id="study-list"></div>
<p class="hint">Maksimal 15 kajian per ruang kerja. Catatan lama tetap tersedia melalui <a href="{{ $workUrl($work,'workspace') }}">catatan wilayah sebelumnya</a>.</p></section>@endif
@if(!$shared)<section id="resume" class="resume" hidden><div><strong id="resume-title"></strong><p id="resume-info"></p></div><a class="secondary" id="resume-link">Lanjutkan kajian →</a></section>@endif
<?php if($shared&&$canWorkspace): ?>
<div id="highlights" class="highlights"></div>
<div class="overview-grid"><section class="panel"><h2>Perbandingan indikator</h2><label id="chart-picker" hidden>Indikator<select id="overview-select"></select></label><div id="overview-chart"></div></section>
<section class="panel"><h2>{{ $shared?'Gambaran kondisi daerah':'Temuan untuk ditelaah' }}</h2><div id="insights"></div><a class="quiet" href="{{ $globalUrl('analysis') }}">Telaah hasil →</a></section></div>
<?php elseif(!$canWorkspace): ?><p>Hubungi pengelola untuk akses data wilayah.</p><?php endif; ?>
@if(!$shared)
<section class="panel professional-start"><h2>{{ $planner?'Pekerjaan perencanaan':'Pekerjaan penelaahan' }}</h2><div class="links">
<a href="{{ $stageUrl('evaluation') }}"><strong>{{ $planner?'Susun hubungan kinerja dan anggaran':'Periksa koherensi dan capaian' }}</strong><span>{{ $planner?'Hubungkan sasaran, intervensi dan outcome.':'Telaah target, realisasi dan bukti pendukung.' }}</span></a>
<a href="{{ $stageUrl('recommendation') }}"><strong>{{ $planner?'Bandingkan alternatif intervensi':'Rumuskan temuan dan tindak lanjut' }}</strong><span>{{ $planner?'Catat alternatif berdasarkan analisis.':'Catat kesenjangan dan dasar temuan.' }}</span></a>
<a href="{{ $stageUrl('report') }}"><strong>{{ $planner?'Susun rancangan kajian':'Susun bahan telaah' }}</strong><span>Rangkum catatan dan bukti yang tersedia.</span></a>
</div></section>
@endif
@if($shared)
<section class="shared-choices" aria-label="Pilih pekerjaan"><h2>Apa yang ingin Anda kerjakan?</h2><div class="choice-grid">
<a class="choice-card choice-planner" href="{{ $workUrl('planner') }}"><span class="choice-heading">Perencana</span><span>Kenali masalah, susun sasaran, pilih intervensi dan rancang kegiatan berdasarkan bukti.</span><strong>Mulai perencanaan <span aria-hidden="true">→</span></strong></a>
<a class="choice-card choice-auditor" href="{{ $workUrl('auditor') }}"><span class="choice-heading">Auditor</span><span>Periksa koherensi, ketercapaian, keselarasan anggaran dan rumuskan tindak lanjut.</span><strong>Mulai penelaahan <span aria-hidden="true">→</span></strong></a>
</div></section>
@endif

@else
<div class="page-title"><h1>{{ $inKajian?$steps[$section][0]:$nav[$area] }}</h1><p>{{ $steps[$section][1] }}</p></div>
@if($shared && $section!=='workspace')<div class="explore-context shared-handoff"><span>Gunakan wilayah dan periode aktif untuk melanjutkan pekerjaan.</span><div class="actions"><a class="secondary" href="{{ $workUrl('planner',$section) }}">Lanjutkan sebagai Perencana</a><a class="secondary" href="{{ $workUrl('auditor',$section) }}">Lanjutkan sebagai Auditor</a></div></div>@elseif(!$shared&&!$inKajian)<div class="explore-context"><span>Hasil mengikuti wilayah dan periode aktif. Untuk mencatatnya sebagai bagian kajian, buka tahap yang sesuai.</span><a class="secondary" href="{{ $stageUrl($section) }}">Gunakan dalam kajian →</a></div>@endif
@if($inKajian)<nav class="step-track" aria-label="Tahap kajian">@foreach($steps as $id=>$item)<a href="{{ $stageUrl($id) }}" @if($section===$id) aria-current="step" @endif><b>{{ array_search($id,array_keys($steps),true)+1 }}</b><span>{{ $item[0] }}</span></a>@endforeach</nav>@endif
@php
$help=[
 'workspace'=>['Apa yang ingin Anda ketahui?','Tentukan wilayah dan periode, lalu tuliskan pertanyaan kajian.'],
 'evidence'=>['Cari dasar yang dapat dipercaya','Mulai dari statistik dan dokumen sumber. Catat bukti yang relevan; jangan menyimpulkan dari data yang kosong.'],
 'analysis'=>['Bandingkan kondisi dan kecenderungan','Mulai dari ringkasan bukti. Periksa tren, posisi wilayah, dan keterbatasan metode sebelum memilih analisis lanjutan.'],
 'evaluation'=>['Apakah rencana mencapai sasaran?','Bandingkan target dengan realisasi yang setara. Telaah dokumen dan anggaran; jangan menyamakan indikator atau periode yang berbeda.'],
 'recommendation'=>['Apa tindak lanjut yang layak?','Pertimbangkan bukti, kewenangan dan batas informasi. Jika bukti belum memadai, catat alternatif untuk telaah.'],
 'report'=>['Siapkan bahan yang dapat ditinjau','Muat ringkasan, tinjau catatan setiap langkah, dan cetak atau unduh bahan kajian.']
];
if($planner){
 $help['evaluation']=['Hubungkan sasaran dengan tindakan','Gunakan lembar hubungan kinerja untuk mencatat variabel indikator, output, penerima manfaat, outcome dan rujukan pembiayaan.'];
 $help['recommendation']=['Bandingkan pilihan secara hati-hati','Gunakan hasil analisis yang tersedia dan pertimbangan kewenangan, biaya serta manfaat.'];
}
$stepKeys=array_keys($steps);$stepIndex=array_search($section,$stepKeys,true);
@endphp
@if($inKajian && $mode==='guided')<aside class="guidance"><strong>{{ $help[$section][0] }}</strong><p>{{ $help[$section][1] }}</p></aside>@endif
@if($section==='evidence' && $canWorkspace)
<section class="panel"><h2>Temukan data dan dokumen</h2><p>Cari menurut topik atau kata kunci dalam ruang kerja yang diizinkan. Hasil mengikuti wilayah dan periode ini; pencarian isi arsip memiliki batas cakupan.</p><form id="source-search" action="/pi/m12-workspace" method="get" class="form-grid"><input type="hidden" name="region" value="{{ $context['region'] }}"><input type="hidden" name="year" value="{{ $context['year'] }}"><input type="hidden" name="scope" value="{{ $context['scope'] }}"><input type="hidden" name="step" value="5"><input type="hidden" name="run" value="search"><label>Kata kunci<input name="query" maxlength="120" required placeholder="Contoh: kemiskinan"></label><button class="primary">Cari sumber</button></form><div id="matches" role="status"></div><p class="hint">Pilihan topik membantu pencarian, bukan klasifikasi dokumen otomatis.</p><div class="evidence-topics"><button type="button" data-topic="kemiskinan">Statistik</button><button type="button" data-topic="RPJMD">Perencanaan</button><button type="button" data-topic="peraturan">Regulasi</button><button type="button" data-topic="DPA">Anggaran</button></div></section>
@endif
@if($canWorkspace && $canDraft && !$shared && $study!=='' && in_array($section,['evidence','analysis','evaluation','recommendation','report'],true))
<section class="panel" id="evidence-register"><div class="section-heading"><div><h2>Rujukan kajian</h2><p>Rujukan tersimpan untuk kajian ini. Data diperiksa ulang saat ditautkan; bukan bukti kesetaraan indikator, nominal atau keputusan sah.</p></div><button class="secondary" type="button" id="evidence-reload">Muat ulang</button></div>
<p id="evidence-register-status" role="status">Memuat rujukan…</p><div id="evidence-register-list"></div><p class="hint">Maksimal 10 rujukan per kajian. Buka sumber asli untuk memastikan cakupan dan mutakhirnya data.</p></section>
@endif
@if($canWorkspace && $canDraft && !$shared && $study!=='' && in_array($section,['evidence','analysis','evaluation','recommendation','report'],true))
<section class="panel" id="analysis-register"><div class="section-heading"><div><h2>Analisis tersimpan</h2><p>Catatan rujukan hasil yang pernah diperiksa ulang untuk kajian ini; hasil tetap eksploratif atau tertahan mengikuti sumber.</p></div><button type="button" class="secondary" id="analytical-reload">Muat ulang</button></div>
<p id="analytical-status" role="status">Memuat daftar analisis…</p><div id="analytical-list"></div></section>
@endif
@if($canWorkspace && in_array($section,['evidence','analysis','evaluation','recommendation','report'],true))
<section class="panel integrated-panel" id="bound-panel">
<div class="section-heading"><div><h2>Ringkasan berbasis bukti</h2><p>Gambaran kondisi berdasarkan data PI, lengkap dengan sumber dan batas kesimpulan.</p></div><span class="pill" id="bound-state">Belum dimuat</span></div>
<button class="primary" type="button" id="load-bound">Tampilkan ringkasan</button>
<p id="bound-status" role="status" class="empty">Pilih Tampilkan ringkasan untuk membaca hasil yang tersedia.</p>
<div id="bound-content" hidden>

<div id="bound-chart" hidden><h3>Grafik berdasarkan seri sumber</h3><label>Pilih indikator<select id="bound-series"></select></label><p id="bound-unit" class="hint"></p><div id="bound-bars"></div><div class="table-scroll" tabindex="0" role="region" aria-label="Tabel nilai indikator"><table class="evidence-table"><thead><tr><th>Periode / pembanding</th><th>Nilai</th></tr></thead><tbody id="bound-table"></tbody></table></div></div>
<div id="bound-narrative" class="narrative-grid"></div><details><summary>Dasar kesimpulan</summary><div id="bound-facts"></div></details><details open><summary>Batas kesimpulan</summary><ul id="bound-holds"></ul></details>
<p class="hint">Hasil mengikuti cakupan sumber. Periksa kesetaraan satuan, periode, dan wilayah.</p>
<?php if($canDraft||$canReview): ?>
<details class="assist"><summary>Bantu saya merumuskan pertanyaan kajian</summary>
<p>AI dapat menghubungkan beberapa indikator wilayah ini menjadi satu pertanyaan untuk ditelaah. Periksa dahulu seluruh konteks statistik yang akan dikirim.</p>
<button type="button" id="preview-ai" class="secondary">Periksa data untuk AI</button>
<div id="ai-preview" hidden><div id="ai-material"></div><label>Layanan yang sudah dikonfigurasi<select id="provider"><option value="gemini">Gemini</option><option value="openai">OpenAI</option><option value="groq">Groq</option><option value="deepseek">DeepSeek</option><option value="openrouter">OpenRouter</option></select></label>
<label class="approval"><input id="agree" type="checkbox"> Saya memastikan seluruh data di atas bersifat publik dan menyetujui pengiriman ke penyedia yang dipilih. Catatan pribadi tidak dikirim.</label>
<button type="button" id="ask-ai" class="primary" disabled>Susun pertanyaan</button></div>
<p id="ai-status" role="status"></p><div id="ai-answer"></div></details>
<?php endif; ?>
</div>
@if($section==='report')<div class="actions report-actions"><button type="button" class="secondary" id="export-review" disabled>Unduh bahan kajian (.json)</button><button type="button" class="secondary" id="print-review" disabled>Cetak bahan kajian</button></div><p class="hint">Draf, fakta, sumber dan batasan; bukan laporan yang disahkan atau rekomendasi keputusan otomatis.</p>@endif
</section>
@endif

@if(!$shared&&$canDraft&&$study!==''&&in_array($section,['evaluation','recommendation','report'],true))
<section class="panel integrated-panel" id="pob-panel">
<div class="section-heading"><div><h2>{{ $section==='evaluation'?'Pohon kinerja dan anggaran':($section==='recommendation'?'Temuan dan tindak lanjut kinerja':'Ringkasan kinerja dan anggaran') }}</h2><p>Hubungkan sasaran, indikator, variabel, program dan hasil yang ingin dicapai. Hubungan ditentukan dari dokumen kajian, bukan dari jenis IKU, IKD atau IKK.</p></div></div>
<p id="pob-status" role="status">Memuat peta kajian Anda…</p>
<div class="actions"><button type="button" id="pob-reload" class="secondary">Muat ulang</button><button type="button" id="pob-export" class="secondary" disabled>Unduh ringkasan kajian</button></div>
@if($section==='evaluation')
<div id="pob-editor" hidden>
<h3>1. Susun unsur kinerja</h3><p class="hint">Tambahkan unsur yang tercantum dalam sumber. Untuk anggaran, gunakan baris RKA yang tidak tumpang tindih, kode unik, dan nominal rupiah. Target dan realisasi mengikuti tahun kajian.</p>
<div id="pob-nodes" class="pob-elements"></div><button type="button" id="pob-add-node" class="secondary">+ Tambah unsur</button>
<h3>2. Hubungkan unsur</h3><p class="hint">Pilih asal, tujuan dan jenis hubungan. Untuk formula, hubungkan variabel ke indikator sebagai komponen; urutan 1 = pembilang/angka pertama, 2 = penyebut/angka kedua. Bobot 0–1 hanya untuk rata-rata berbobot.</p>
<div id="pob-links" class="pob-elements"></div><button type="button" id="pob-add-link" class="secondary">+ Tambah hubungan</button>
<div class="actions"><button type="button" id="pob-save" class="primary">Simpan dan hitung kajian</button></div>
</div>
@endif
<h3>3. Peta hubungan yang direncanakan</h3><div id="pob-tree"></div>
<h3>4. Formula, target dan capaian yang dicatat</h3><div id="pob-measures"></div>
<h3>5. Anggaran yang terhubung</h3><div id="pob-budget"></div>
<h3>6. Hal yang perlu diperiksa</h3><div id="pob-recommendations"></div>
<p class="hint">Angka merupakan isian kajian atau perhitungan dari isian. Rujukan yang tersimpan bukan verifikasi angka. Kontribusi kausal belum dibuktikan, dan anggaran terkait beberapa hasil tidak dibagi atau dijumlahkan berulang.</p>
</section>
@endif

@if(!$shared&&$canDraft&&$study!==''&&in_array($section,['recommendation','report'],true))
<section class="panel integrated-panel" id="decision-panel">
<div class="section-heading"><div><h2>{{ $section==='recommendation'?($planner?'Bandingkan alternatif kebijakan':'Telaah alternatif dan tindak lanjut'):'Bahan penelaahan keputusan' }}</h2><p>Bandingkan kondisi tanpa perubahan dengan intervensi yang mungkin dilakukan. Gunakan sasaran dari evaluasi kinerja dan rujukan yang telah disimpan dalam kajian ini.</p></div></div>
<p id="decision-status" role="status">Memuat kajian keputusan…</p>
<div class="actions"><button type="button" class="secondary" id="decision-reload">Muat ulang</button><button type="button" class="secondary" id="decision-export" disabled>Unduh bahan telaah</button></div>
@if($section==='recommendation')
<div id="decision-editor" hidden>
<h3>Pertanyaan keputusan</h3><div id="decision-question"></div>
<h3>Alternatif dan pembanding</h3><p class="hint">Tambahkan kondisi tanpa perubahan sebagai pembanding dan minimal satu pilihan intervensi. Tuliskan manfaat yang diharapkan, biaya, kelayakan, risiko, mitigasi serta kewenangan; jangan mengisi angka tanpa dasar.</p><div id="decision-options"></div><button type="button" class="secondary" id="decision-add">+ Tambah alternatif</button>
<h3>Pilihan untuk diajukan</h3><div id="decision-followup" class="draft-grid"></div>
<div class="actions"><button type="button" class="primary" id="decision-save">Simpan draf</button><button type="button" class="secondary" id="decision-prepare" disabled>Siapkan bahan telaah</button><button type="button" class="secondary" id="decision-reopen" disabled>Buka kembali draf</button></div>
</div>
@endif
<h3>Perbandingan alternatif tersimpan</h3><div id="decision-comparison"></div>
<h3>Catatan tindak lanjut</h3><div id="decision-summary"></div>
<h3>Kelengkapan bahan telaah</h3><div id="decision-issues"></div>
<details><summary>Riwayat persiapan bahan</summary><ul id="decision-events"></ul></details>
<p class="hint">Bahan telaah bersifat pribadi dan belum disahkan. Rujukan tercatat bukan validasi angka atau dampak. Tidak ada penilaian kausal, pemeringkatan otomatis, realokasi atau persetujuan resmi. Jika sumber kajian berubah, siapkan ulang bahan telaah.</p>
</section>
@endif

@if(!$shared&&$section==='evaluation')
<section class="panel integrated-panel performance-panel" id="performance-panel">
<div class="section-heading"><div><h2>{{ $study!==''?'Catatan ringkas kinerja':($planner?'Rancang hubungan kinerja':'Telaah hubungan kinerja') }}</h2><p>Hubungkan indikator, tindakan, penerima manfaat dan pendanaan. Gunakan ringkasan bukti di atas dan dokumen sumber yang dapat diakses.</p></div><span class="pill" id="performance-state">Draf pribadi</span></div>
@if($canDraft)
<p class="hint">Catatan ringkas mengikuti identitas kajian, wilayah, tahun dan ruang kerja. Isian merupakan catatan Anda, bukan hubungan atau nominal yang sudah disahkan.</p>
<form id="performance-form">
@php
$performanceFields=['indicator'=>'Indikator / sasaran','formula'=>'Definisi dan rumus indikator','unit'=>'Satuan indikator','variable'=>'Variabel pembentuk yang ingin dipengaruhi','source'=>'Rujukan dokumen / bukti indikator','period'=>'Periode dan cakupan sumber','intervention'=>'Program / kegiatan / subkegiatan','output'=>'Output yang direncanakan atau tercapai','beneficiaries'=>'Penerima manfaat dan cakupan','outcome'=>'Outcome yang diharapkan atau diamati','budget'=>'Anggaran (nominal, mata uang dan jenis)','budget_source'=>'Rujukan RKA / DPA / realisasi'];
@endphp
<div class="draft-grid">@foreach($performanceFields as $key=>$label)<label>{{ $label }}<textarea data-performance-field="{{ $key }}" maxlength="150" rows="2" disabled></textarea></label>@endforeach</div>
<div class="actions"><button type="submit" class="primary" id="performance-save" disabled>Simpan dan periksa kelengkapan</button><button type="button" class="secondary" id="performance-reload">Muat ulang</button><button type="button" class="secondary" id="performance-export" disabled>Unduh lembar draf</button></div>
</form><p id="performance-status" role="status">Memuat lembar pribadi…</p><ul id="performance-gaps"></ul>
@else<p>Anda dapat menelaah bukti yang tersedia; pengisian lembar pribadi mengikuti hak penyimpanan yang sudah berlaku.</p>@endif
<p class="hint">Kelengkapan isian tidak membuktikan efektivitas, kesetaraan indikator, keabsahan nominal atau hubungan sebab-akibat.</p>
</section>
@endif
@if($shared&&$section==='evaluation')
<section class="panel"><h2>Kinerja, hasil dan anggaran</h2><p>Untuk menyusun pohon kinerja, formula indikator dan hubungan RKA, buka kajian pribadi di ruang Auditor atau Perencana. Dashboard bersama tidak menampilkan catatan pribadi.</p><p>Telusuri rujukan RKA, DPA atau realisasi melalui pencarian dokumen. Nilai anggaran dan keterkaitan program belum otomatis divalidasi.</p><a class="secondary" href="{{ $globalUrl('evidence') }}">Cari dokumen anggaran →</a></section>
@endif
@if($section==='workspace')
@if($study!=='')<section class="panel"><h2>Konteks kajian</h2><p>Wilayah dan periode melekat pada kajian ini. Jika konteks lain dibutuhkan, buat kajian baru.</p><a class="secondary" href="{{ $workUrl($work) }}">Kembali ke daftar kajian</a></section>@else
<section class="panel"><h2>Wilayah dan periode</h2><p>{{ $shared?'Terapkan pilihan untuk dashboard dan ruang kerja berikutnya.':'Terapkan pilihan sebelum menulis catatan. Catatan mengikuti wilayah dan periode aktif di atas.' }}</p><form method="get" action="/pi/planning" class="form-grid"><input type="hidden" name="area" value="workspace"><input type="hidden" name="section" value="workspace"><input type="hidden" name="mode" value="{{ $mode }}"><input type="hidden" name="work" value="{{ $work }}"><input type="hidden" name="remember" value="1"><label>Cari nama wilayah<input id="region-search" type="search" placeholder="Contoh: Sleman atau Jawa Barat" autocomplete="off"></label><label>Wilayah kajian<select id="region-select" name="region" required>@foreach($regions as $code=>$name)<option value="{{ $code }}" @selected((string)$code===(string)$context['region'])>{{ $name }}</option>@endforeach @if(!array_key_exists($context['region'],$regions))<option value="{{ $context['region'] }}" selected>{{ $regionName }}</option>@endif</select></label><p class="hint" id="region-status" role="status">Daftar wilayah berdasarkan katalog BPS tersimpan.</p><label>Tahun<input name="year" type="number" min="1900" max="2100" required value="{{ $context['year'] }}"></label><button class="primary">Terapkan pilihan</button></form>@if($mode==='professional')<details><summary>Pilihan wilayah lanjutan</summary><p class="hint">Jika wilayah belum ada dalam daftar, masukkan kode BPS empat digit. Ketersediaan data akan mengikuti sumber PI.</p><form method="get" action="/pi/planning" class="form-grid"><input type="hidden" name="area" value="workspace"><input type="hidden" name="section" value="workspace"><input type="hidden" name="mode" value="{{ $mode }}"><input type="hidden" name="work" value="{{ $work }}"><input type="hidden" name="year" value="{{ $context['year'] }}"><input type="hidden" name="remember" value="1"><label>Kode wilayah BPS<input name="region" pattern="[0-9]{4}" maxlength="4" required></label><button class="secondary">Gunakan wilayah lain</button></form></details>@else<p class="hint">Jika nama wilayah belum tersedia, hubungi pengelola katalog.</p>@endif</section>@endif
@elseif($section==='report')
<p class="hint">Periksa kembali catatan dan sumber sebelum membagikan bahan kajian. Keputusan akhir tetap pada penelaah.</p>
@elseif($canWorkspace)
<section class="panel result-panel"><div class="section-heading"><div><h2>{{ $section==='evidence'?'Data yang tersedia':($section==='analysis'?'Analisis wilayah':($section==='evaluation'?'Telaah capaian':'Pilihan untuk ditelaah')) }}</h2><p>Hasil berasal dari pengolahan PI. Analisis spasial hanya ditampilkan sesuai kelayakan periode dan batas wilayah; peta tidak dibuat jika sumber belum lolos.</p></div><span class="pill" id="result-state">Belum dimuat</span></div>
<form id="result-form" class="form-grid"><label>Jenis hasil<select id="task">
@if($section==='evidence')<option value="data">Data dan sumber</option>
@elseif($section==='analysis')<option value="trend">Tren dan perbandingan</option><option value="forecast">Perkiraan kondisi mendatang</option><option value="sae">Estimasi wilayah kecil</option><option value="spatial">Pola antarwilayah</option><option value="causal">Evaluasi dampak</option>
@elseif($section==='evaluation')<option value="evaluation">Target dan realisasi</option>
@else<option value="recommendation">Kajian alternatif</option><option value="portfolio">Portofolio intervensi</option>@endif
</select></label><button class="primary" type="submit">Tampilkan hasil</button></form>
<div id="result-message" class="empty" role="status">Pilih jenis hasil, lalu tampilkan. Tidak ada data contoh.</div><div id="result-content" hidden><p id="result-limits" role="status" class="hint"></p><div class="metric-row"><div><span>Baris hasil</span><strong id="result-count"></strong></div><div><span>Lingkup</span><strong id="result-scope"></strong></div></div><div id="chart-panel" hidden><h3>Perbandingan dalam satu seri</h3><label>Seri indikator<select id="series"></select></label><div id="chart" class="chart"></div><p id="chart-caption" class="hint"></p></div><div id="rows"></div><details><summary>Sumber dan batas hasil</summary><pre id="context-result"></pre></details><div class="actions"><button type="button" id="download" class="secondary">Unduh cuplikan hasil (.json)</button>@if($canDraft && !$shared && $study!=='')<button type="button" id="save-analytical" class="primary" disabled>Periksa ulang dan simpan rujukan analisis</button>@endif</div></div>
</section>
@endif
@if($canWorkspace)<details class="panel specialist"><summary>Rincian dan fungsi lanjutan</summary><p class="hint">Fungsi berikut masih menggunakan halaman tersendiri.</p><div class="links">
@if($canWorkspace)<a target="_blank" rel="noopener" href="{{ $w }}&amp;step={{ $section==='evidence'?5:($section==='evaluation'?4:($section==='analysis'||$section==='report'?6:1)) }}"><strong>Dokumen, dasar hukum dan perencanaan</strong><span>Telusuri bukti dan fungsi lengkap pada ruang kerja yang sudah tersedia. ↗</span></a>@endif
@if($canWorkspace)<a target="_blank" rel="noopener" href="{{ $analysis }}"><strong>Narasi dan visualisasi pembangunan</strong><span>Buka analisis PI berdasarkan wilayah dan periode ini. ↗</span></a><a target="_blank" rel="noopener" href="/pi/m10-operational?{{ http_build_query($legacy) }}"><strong>Analisis lanjutan</strong><span>Telusuri metode, sumber dan rincian hasil. ↗</span></a>@endif
</div></details>@endif
@endif
@if($inKajian)
<section class="panel integrated-panel" id="draft-panel">
<div class="section-heading"><div><h2>Catatan kajian</h2><p>Catatan pribadi pada kajian aktif, atau catatan wilayah sebelumnya jika belum memilih kajian. Bukan bukti yang telah disahkan.</p></div><span class="pill" id="draft-state"><?= $canDraft?"Belum dimuat":"Hanya baca" ?></span></div>
@if($canDraft)
<p id="draft-status" role="status">Catatan disimpan ke ruang privat akun Anda hanya bila Anda menekan Simpan.</p>
<form id="draft-form">
@php
$draftFields=['workspace'=>['title'=>'Judul kajian','question'=>'Pertanyaan yang ingin dijawab'],'evidence'=>['evidence'=>'Catatan dan rujukan bukti'],'analysis'=>['analysis'=>'Masalah dan interpretasi Anda'],'evaluation'=>['evaluation'=>'Catatan evaluasi'],'recommendation'=>['recommendation'=>'Alternatif dan pertimbangan'],'report'=>['title'=>'Judul kajian','question'=>'Pertanyaan kajian','evidence'=>'Bukti','analysis'=>'Analisis','evaluation'=>'Evaluasi','recommendation'=>'Alternatif','conclusion'=>'Kesimpulan sementara']];
@endphp
<div class="draft-grid">@foreach($draftFields[$section] as $key=>$label)<label>{{ $label }}@if($key==='title')<input data-draft-field="{{ $key }}" maxlength="100" disabled>@else<textarea data-draft-field="{{ $key }}" rows="3" maxlength="2000" disabled></textarea>@endif</label>@endforeach</div>
<div class="actions"><button type="submit" class="primary" id="save-draft" disabled>Simpan catatan</button><button type="button" class="secondary" id="reload-draft">Muat ulang catatan</button></div>
</form>
<div id="print-notes" class="print-notes"></div>
@else<p>Peran Anda dapat menelaah hasil; penyimpanan catatan pribadi tersedia bagi analis dan admin institusi.</p>@endif
</section>

@endif
@if($inKajian && $mode==='guided')<nav class="stage-navigation" aria-label="Langkah sebelumnya dan berikutnya">@if($stepIndex>0)<a class="secondary" href="{{ $stageUrl($stepKeys[$stepIndex-1]) }}">← {{ $steps[$stepKeys[$stepIndex-1]][0] }}</a>@endif @if($stepIndex<count($stepKeys)-1)<a class="primary" href="{{ $stageUrl($stepKeys[$stepIndex+1]) }}">{{ $steps[$stepKeys[$stepIndex+1]][0] }} →</a>@endif</nav>@endif
<div class="notice"><strong>Bahan telaah</strong><p>Data yang belum tersedia tidak berarti nol. Hasil perlu ditinjau sebelum digunakan untuk keputusan.</p></div>
</main><footer>Planning Intelligence · Ruang kerja lokal</footer></div></div></body></html>
