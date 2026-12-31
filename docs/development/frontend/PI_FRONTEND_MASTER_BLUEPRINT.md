# Planning Intelligence — Master blueprint UI/UX
Proposal untuk persetujuan pemilik. Berbasis mandat M15, arsitektur M15.2, evidence R3 (515 fingerprint, 110 rute, lima file stage terverifikasi), dan keluhan owner. Desain target bukan klaim sudah terimplementasi.

## 1. Arsitektur pengalaman
Sidebar GLOBAL stabil: Beranda, Ruang Kerja, Data dan Bukti, Analisis Pembangunan, Evaluasi Perencanaan, Rekomendasi, Laporan. Pengaturan berada di profil/area admin berotorisasi, bukan kartu beranda. Sidebar tidak menggulir/meningkatkan indeks tahap, dan tidak merepresentasikan langkah 1–6. Hanya entry Ruang Kerja menampilkan pipeline kajian, area global lain membuka katalog/view lintas kajian yang sah. Tidak ada sidebar kedua atau kartu tahapan global.
Header konsisten: nama kajian (jika aktif), wilayah bernama, periode, status simpan, cari, akun. Menu global dan tahap memiliki state terpisah: area, study_id, step, mode, filters, tab. URL riil hanya setelah route contract ditetapkan; jangan menyusun ulang endpoint JSON atau POST menjadi navigasi HTML. Deep link kajian memiliki ID stabil dan pilihan tahap; back/reload mempertahankan konteks. Perubahan kajian atau konteks meminta konfirmasi untuk data belum tersimpan.
Beranda: lanjutkan kajian aktual, mulai kajian, ringkasan pekerjaan yang sah, pencarian. Tanpa KPI kosong/palsu atau daftar modul teknis. Empty state sederhana "Belum ada kajian — Mulai kajian".
Ruang Kerja: daftar/buka/buat kajian, judul, pertanyaan pembangunan, wilayah, periode, status dan aktivitas aktual; ruang kerja kajian tunggal dengan satu strip stepper horizontal atau navigasi progres lokal. Guided: satu tindakan utama dan petunjuk. Profesional: lompat tahap yang diizinkan, metode detail, filter, bukan wizard wajib. Tidak menggeser sidebar ketika tahap berubah.

## 2. Enam langkah kerja
| Langkah | Input dan tindakan | Hasil, keberlanjutan dan fallback |
|---|---|---|
| Tentukan konteks | Pilih provinsi/kabupaten/kota melalui nama, pencarian dan jenjang; periode dan topik; tulis pertanyaan | ID kajian independen; tampilkan nama wilayah, bukan kode BPS, internal ID diselesaikan server |
| Kenali kondisi | Telusuri data, dokumen, regulasi, asal dan versi; pilih bukti relevan | Bukti terikat kajian; tampilkan sumber, periode/definisi, cakupan dan ketidaktersediaan |
| Pahami permasalahan | Pilih pertanyaan, indikator dan perbandingan; analisis statistik sesuai metode tersedia | Ringkasan fakta, grafik, peta jika data layak, tren, interval dan batasan; jangan klaim kausalitas/forecast tervalidasi tanpa bukti |
| Evaluasi perencanaan | Telaah target–realisasi, program, anggaran, regulasi, hubungan antar dokumen | Keselarasan yang terverifikasi; ketidaksetaraan periode/definisi dan nominal fiskal HOLD jelas |
| Rumuskan tindak lanjut | Opsi, prioritas, alasan, kewenangan, biaya dan efektivitas bila cukup bukti | Alternatif dengan sumber dan risiko; abstain bila bukti kurang; tidak ada keputusan otomatis |
| Susun hasil kajian | Narasi, visual, tabel, bukti, penelaahan, ekspor yang tersedia | Draft dan hasil disahkan dibedakan; traceable, eksplisit status dan scope; tidak menyajikan receipt teknis sebagai laporan |

## 3. Area global, isi dan batas
| Area | Fungsi global | Jika kajian aktif |
|---|---|---|
| Beranda | Pekerjaan dan ringkasan yang benar-benar tersedia | Lanjutkan kajian |
| Ruang Kerja | Manajemen daftar kajian dan enam tahap | Tahap lokal, one shell |
| Data dan Bukti | Katalog sumber, dokumen, regulasi, pencarian | Pilih dan lampirkan referensi |
| Analisis Pembangunan | Jelajahi indikator, visualisasi dan metode | Bawa hasil ke tahap masalah |
| Evaluasi Perencanaan | Jelajahi target/realisasi, crosswalk dan review | Bawa hasil ke tahap evaluasi |
| Rekomendasi | Telaah alternatif berbasis bukti | Bawa hasil ke tahap tindak lanjut |
| Laporan | Daftar draft/laporan dan ekspor yang didukung | Susun hasil; reviewer sesuai izin |
Tidak membuka page prototype atau tab baru untuk fungsi rutin. Gunakan komponen/adaptor Laravel dalam shell; pertahankan URL legacy untuk kompatibilitas dan uji parity. Preview file sumber/PDF boleh tab terpisah dengan indikasi jelas, bukan tempat menyelesaikan alur utama.

## 4. Identitas dan data (kontrak target, bukan migrasi DB)
study_id opaque server-generated independent; tenant/user identity dari sesi server; judul, pertanyaan, region_id internal, label resmi, period, focus dan mode; referensi sumber dengan ID/versi, definisi/satuan/periode, asal, hasil analisis versi dan claim qualification; draft revision untuk optimistic concurrency, status simpan; keputusan reviewer terpisah. Satu wilayah/tahun dapat memiliki beberapa kajian. Bedakan state persisten server vs preferensi non-sensitif UI. Uji cross-tenant IDOR, duplicate, concurrent edit, reload, conflict retry, delete/archive sesuai existing capabilities dan persetujuan. Jangan menyimpan kunci atau bukti sensitif di browser.
Katalog wilayah: evaluasi data dan adapter BPS existing; gunakan nama + jenis + induk, fuzzy/search terkontrol, pagination untuk daftar besar, kode internal sebagai nilai bukan label. Jika official mapping tidak tersedia, tampilkan kendala dan pilihan yang benar-benar qualified; jangan membuat nama/kode. Jangan request BPS atau ubah API key dari paket ini.
Pencarian: input natural, daftar hasil di shell, filter jenis/tanggal/wilayah dan scope; hanya rujuk data yang pengguna berhak akses. Tidak mengganti query engine, jangan perluas klaim cakupan. Tangani halaman kosong, hasil tidak cukup, error.

## 5. UI premium dan presentasi
Identitas visual khas PI: palet biru tua/teal netral sebagai saran, latar terang berhirarki, tipografi sans humanist, satu set ikon, konsistensi grid/spasi, fokus keyboard jelas, status teks bukan warna saja. Review pilihan desain oleh pemilik, jangan menyalin interface proprietary. Konten utama dominan; ringkasan naratif dahulu, visual besar proporsional, detail dan metode progresif; tabel sortable/scroll yang sesuai sumber, filter bertahan. Grafik: unit, periode, label, legenda, sumber, interaksi zoom/filter bila didukung dan alternatif tabel; peta: legenda, boundary period dan coverage qualified. Jangan membuat grafik/peta ketika data tidak ada; jangan menyamarkan HOLD. Responsif dan accessible; skeleton non-fiktif, progress yang benar, retry, empty state, adaption keyboard/touch. Pengujian browser dan usability nyata, bukan skor CSS.

## 6. AI dan batas hak akses
AI via API existing (opsional), konteks evidence yang diverifikasi, preview data yang dikirim dan persetujuan sesuai M14, jangan kirim credential, data privat tanpa otorisasi atau menambahkan izin. AI narasi membantu memahami hasil; bukan pengganti statistik/klaim keputusan. Batasan dan provenance terintegrasi; hasil AI dipisah dari hasil engine. Admin hanya untuk konfigurasi layanan, credential, maintenance, backup/restore, log, receipt verifikasi dan audit teknis. Persona tidak membuat role baru: viewer, analyst, reviewer, institution admin, superadmin adalah kandidat existing; cocokkan konfigurasi aktual. Backend enforce tenant, auth, role, CSRF dan method per operasi. Pengguna tidak perlu memahami M10/M12, R3, SHA, render receipt, API, kode BPS. Informasi ketidakpastian dan sumber tetap ada dalam bahasa pembangunan.
 
## 7. Kontrak migrasi dan acceptance
Setiap halaman/route/action mempunyai target area, tugas pengguna, engine/call contract, method, payload, expected output, hak akses, state, error, sumber, gate, bukti sebelum/sesudah dan rollback implementasi berikutnya. Jangan hapus old route sampai parity dan akses diuji; tidak menambah dashboard tambal sulam. Backend service/console/diagnostic tidak otomatis menjadi menu. Audit lokal menghasilkan matriks kandidat; setiap UNCLASSIFIED, dynamic, controller resolution dan scope mismatch harus diputuskan review. Uji skenario nyata guided dan professional; matrix regression M01–M14, benchmark, portabilitas, lisensi, deployment, review/export, market evidence, owner approval tetap wajib.
