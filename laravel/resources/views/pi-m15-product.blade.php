
<!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Planning Intelligence · Ruang kerja perencanaan</title><link rel="stylesheet" href="/pi-product/product.css?r=fe03-1"><script defer src="/pi-product/product.js?r=fe03-1"></script><script defer src="/pi-product/integration.js?r=fe03-1"></script></head>
<body class="pi-design" data-design-system="fe03" data-can-draft="<?= $canDraft?'1':'0' ?>" data-region="{{ $context['region'] }}" data-year="{{ $context['year'] }}" data-scope="{{ $context['scope'] }}" data-area="{{ $area }}" data-section="{{ $section }}" data-mode="{{ $mode }}">
@php
$nav=['home'=>'Beranda','workspace'=>'Ruang kerja','evidence'=>'Data dan bukti','analysis'=>'Analisis pembangunan','evaluation'=>'Evaluasi perencanaan','recommendation'=>'Rekomendasi','report'=>'Laporan'];
$steps=['workspace'=>['Tentukan konteks','Tetapkan wilayah dan periode kajian.'],'evidence'=>['Kenali kondisi','Temukan fakta dan dokumen sumber.'],'analysis'=>['Pahami masalah','Pelajari tren, ketimpangan dan risiko.'],'evaluation'=>['Evaluasi rencana','Periksa target, program dan anggaran.'],'recommendation'=>['Rumuskan tindak lanjut','Telaah pilihan berdasarkan bukti.'],'report'=>['Susun hasil kajian','Tinjau sumber dan siapkan bahan laporan.']];
$base=['region'=>$context['region'],'year'=>$context['year'],'mode'=>$mode];
$globalUrl=fn($id)=>'/pi/planning?'.http_build_query($base+['area'=>$id,'section'=>$id]);
$stageUrl=fn($id)=>'/pi/planning?'.http_build_query($base+['area'=>'workspace','section'=>$id]);
$inKajian=$area==='workspace';
$currentUrl=fn($m)=>'/pi/planning?'.http_build_query(array_replace($base,['area'=>$area,'section'=>$section,'mode'=>$m]));
$legacy=['region'=>$context['region'],'year'=>$context['year'],'scope'=>$context['scope']];
$w='/pi/m12-workspace?'.http_build_query($legacy);
$analysis='/pi/m11-analysis?'.http_build_query($legacy);
$regionName=$regions[$context['region']]??'Wilayah belum terpetakan dalam katalog';
@endphp
<a class="skip" href="#main">Ke isi utama</a>
<div class="app-shell"><aside class="rail" aria-label="Panel aplikasi"><div class="rail-head"><a class="brand" href="{{ $globalUrl('home') }}"><span class="mark">PI</span><span>Planning<br>Intelligence</span></a><button type="button" class="nav-toggle" id="pi-nav-toggle" aria-controls="pi-global-nav" aria-expanded="true" hidden>Menu <span aria-hidden="true">☰</span></button></div>
<div class="rail-menu" id="pi-global-nav"><div class="rail-label">Pekerjaan</div><nav aria-label="Navigasi utama">
@foreach($nav as $id=>$label)
@if($id==='evidence')<div class="rail-label explore-label">Jelajahi</div>@endif
<a class="nav-link" href="{{ $globalUrl($id) }}" @if($area===$id) aria-current="page" @endif><span class="nav-dot" aria-hidden="true"><?= ['home'=>'⌂','workspace'=>'▤','evidence'=>'▥','analysis'=>'↗','evaluation'=>'◎','recommendation'=>'◇','report'=>'▧'][$id] ?></span>{{ $label }}</a>
@endforeach
</nav><div class="rail-foot">
@if($canReview)<a target="_blank" rel="noopener" href="/ai-decision.html">Penelaahan hasil <span aria-hidden="true">↗</span></a>@endif
@if($canAdmin)<a target="_blank" rel="noopener" href="/ai-settings.html">Pengaturan layanan <span aria-hidden="true">↗</span></a>@endif
</div></div></aside>
<div class="body"><header class="topbar"><div class="breadcrumb"><strong>{{ $nav[$area] }}</strong>@if($inKajian)<span class="sep">/</span><span>{{ $steps[$section][0] }}</span>@endif</div><div class="top-right">@if($inKajian)<a href="{{ $currentUrl($mode==='guided'?'professional':'guided') }}">{{ $mode==='guided'?'Mode profesional':'Mode terpandu' }}</a>@endif<span class="local"><i aria-hidden="true"></i> Ruang kerja lokal</span></div></header>
<main id="main" tabindex="-1"><div class="context-bar"><div><span>Wilayah aktif</span><strong>{{ $regionName }}</strong></div><div><span>Periode</span><strong>{{ $context['year'] }}</strong></div><a class="quiet" href="{{ $stageUrl('workspace') }}">Ubah konteks</a></div>
@if($section==='home')
<section class="overview"><div><p class="eyebrow">IKHTISAR WILAYAH</p><h1>Ringkasan pembangunan</h1><p id="pulse" role="status"><?= $canWorkspace?'Menyiapkan data wilayah…':'Pilih pekerjaan sesuai hak akses Anda.' ?></p></div><a class="primary" href="{{ $stageUrl('workspace') }}">Buka ruang kajian →</a></section>
<section id="resume" class="resume" hidden><div><strong id="resume-title"></strong><p id="resume-info"></p></div><a class="secondary" id="resume-link">Lanjutkan kajian →</a></section>
<?php if($canWorkspace): ?>
<div id="highlights" class="highlights"></div>
<div class="overview-grid"><section class="panel"><h2>Perbandingan indikator</h2><label id="chart-picker" hidden>Indikator<select id="overview-select"></select></label><div id="overview-chart"></div></section>
<section class="panel"><h2>Temuan untuk ditelaah</h2><div id="insights"></div><a class="quiet" href="{{ $globalUrl('analysis') }}">Telaah hasil →</a></section></div>
<?php else: ?><p>Hubungi pengelola untuk akses data wilayah.</p><?php endif; ?>

@else
<div class="page-title"><h1>{{ $inKajian?$steps[$section][0]:$nav[$area] }}</h1><p>{{ $steps[$section][1] }}</p></div>
@if(!$inKajian)<div class="explore-context"><span>Hasil mengikuti wilayah dan periode aktif. Untuk mencatatnya sebagai bagian kajian, buka tahap yang sesuai.</span><a class="secondary" href="{{ $stageUrl($section) }}">Gunakan dalam kajian →</a></div>@endif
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
$stepKeys=array_keys($steps);$stepIndex=array_search($section,$stepKeys,true);
@endphp
@if($inKajian && $mode==='guided')<aside class="guidance"><strong>{{ $help[$section][0] }}</strong><p>{{ $help[$section][1] }}</p></aside>@endif
@if($section==='evidence' && $canWorkspace)
<section class="panel"><h2>Temukan data dan dokumen</h2><p>Cari menurut topik atau kata kunci dalam ruang kerja yang diizinkan. Hasil mengikuti wilayah dan periode ini; pencarian isi arsip memiliki batas cakupan.</p><form id="source-search" action="/pi/m12-workspace" method="get" class="form-grid"><input type="hidden" name="region" value="{{ $context['region'] }}"><input type="hidden" name="year" value="{{ $context['year'] }}"><input type="hidden" name="scope" value="{{ $context['scope'] }}"><input type="hidden" name="step" value="5"><input type="hidden" name="run" value="search"><label>Kata kunci<input name="query" maxlength="120" required placeholder="Contoh: kemiskinan"></label><button class="primary">Cari sumber</button></form><div id="matches" role="status"></div></section>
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

@if($section==='workspace')
<section class="panel"><h2>Wilayah dan periode</h2><p>Terapkan pilihan sebelum menulis catatan. Catatan mengikuti wilayah dan periode aktif di atas.</p><form method="get" action="/pi/planning" class="form-grid"><input type="hidden" name="area" value="workspace"><input type="hidden" name="section" value="workspace"><input type="hidden" name="mode" value="{{ $mode }}"><label>Wilayah kajian<select name="region" required>@foreach($regions as $code=>$name)<option value="{{ $code }}" @selected((string)$code===(string)$context['region'])>{{ $name }}</option>@endforeach @if(!array_key_exists($context['region'],$regions))<option value="{{ $context['region'] }}" selected>{{ $regionName }}</option>@endif</select></label><label>Tahun<input name="year" type="number" min="1900" max="2100" required value="{{ $context['year'] }}"></label><button class="primary">Terapkan pilihan</button></form>@if($mode==='professional')<details><summary>Pilihan wilayah lanjutan</summary><p class="hint">Jika wilayah belum ada dalam daftar, masukkan kode BPS empat digit. Ketersediaan data akan mengikuti sumber PI.</p><form method="get" action="/pi/planning" class="form-grid"><input type="hidden" name="area" value="workspace"><input type="hidden" name="section" value="workspace"><input type="hidden" name="mode" value="{{ $mode }}"><input type="hidden" name="year" value="{{ $context['year'] }}"><label>Kode wilayah BPS<input name="region" pattern="[0-9]{4}" maxlength="4" required></label><button class="secondary">Gunakan wilayah lain</button></form></details>@else<p class="hint">Jika nama wilayah belum tersedia, gunakan mode profesional atau hubungi pengelola katalog.</p>@endif</section>
@elseif($section==='report')
<p class="hint">Periksa kembali catatan dan sumber sebelum membagikan bahan kajian. Keputusan akhir tetap pada penelaah.</p>
@else
<section class="panel result-panel"><div class="section-heading"><div><h2>{{ $section==='evidence'?'Data yang tersedia':($section==='analysis'?'Analisis wilayah':($section==='evaluation'?'Telaah capaian':'Pilihan untuk ditelaah')) }}</h2><p>Hasil berasal dari pengolahan yang telah ada di PI.</p></div><span class="pill" id="result-state">Belum dimuat</span></div>
<form id="result-form" class="form-grid"><label>Jenis hasil<select id="task">
@if($section==='evidence')<option value="data">Data dan sumber</option>
@elseif($section==='analysis')<option value="trend">Tren dan perbandingan</option><option value="forecast">Perkiraan kondisi mendatang</option><option value="sae">Estimasi wilayah kecil</option><option value="spatial">Pola antarwilayah</option><option value="causal">Evaluasi dampak</option>
@elseif($section==='evaluation')<option value="evaluation">Target dan realisasi</option>
@else<option value="recommendation">Kajian alternatif</option><option value="portfolio">Portofolio intervensi</option>@endif
</select></label><button class="primary" type="submit">Tampilkan hasil</button></form>
<div id="result-message" class="empty" role="status">Pilih jenis hasil, lalu tampilkan. Tidak ada data contoh.</div><div id="result-content" hidden><div class="metric-row"><div><span>Baris hasil</span><strong id="result-count"></strong></div><div><span>Lingkup</span><strong id="result-scope"></strong></div></div><div id="chart-panel" hidden><h3>Perbandingan dalam satu seri</h3><label>Seri indikator<select id="series"></select></label><div id="chart" class="chart"></div><p id="chart-caption" class="hint"></p></div><div id="rows"></div><details><summary>Sumber dan batas hasil</summary><pre id="context-result"></pre></details><button type="button" id="download" class="secondary">Unduh cuplikan hasil (.json)</button></div>
</section>
@endif
<details class="panel specialist"><summary>Rincian dan fungsi lanjutan</summary><p class="hint">Fungsi berikut masih menggunakan halaman tersendiri.</p><div class="links">
@if($canWorkspace)<a target="_blank" rel="noopener" href="{{ $w }}&amp;step={{ $section==='evidence'?5:($section==='evaluation'?4:($section==='analysis'||$section==='report'?6:1)) }}"><strong>Dokumen, dasar hukum dan perencanaan</strong><span>Telusuri bukti dan fungsi lengkap pada ruang kerja yang sudah tersedia. ↗</span></a>@endif
<a target="_blank" rel="noopener" href="{{ $analysis }}"><strong>Narasi dan visualisasi pembangunan</strong><span>Buka analisis PI berdasarkan wilayah dan periode ini. ↗</span></a><a target="_blank" rel="noopener" href="/pi/m10-operational?{{ http_build_query($legacy) }}"><strong>Analisis lanjutan</strong><span>Telusuri metode, sumber dan rincian hasil. ↗</span></a>
</div></details>
@endif
@if($inKajian)
<section class="panel integrated-panel" id="draft-panel">
<div class="section-heading"><div><h2>Catatan kajian</h2><p>Catatan pribadi pada wilayah dan tahun ini. Bukan bukti yang telah disahkan.</p></div><span class="pill" id="draft-state"><?= $canDraft?"Belum dimuat":"Hanya baca" ?></span></div>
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
