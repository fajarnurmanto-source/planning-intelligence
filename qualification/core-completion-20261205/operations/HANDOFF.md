# PI M02–M05 — serah terima, 5 Desember 2026 WIB

Branch: `codex/pi-core-w1-document-intelligence`. Starting HEAD: `8ae65ec8c1846dc0f86e3863ed31c810efad6eca`. Kode produk terakhir: `463fb69c98081141858235931cef78048abd6e81`; manifest dan CI paket terkualifikasi pada `4570ee405cdbd4361025169dc68516812c6fdcdf`. Commit penutup dokumentasi dapat dilihat pada HEAD branch/PR. Semua perubahan disimpan pada branch development; [PR #81](https://github.com/fajarnurmanto-source/planning-intelligence/pull/81) tetap DRAFT, tanpa merge atau deployment.

## Hasil substantif

- Binding executable absolut mengatasi WindowsApps/PHP finder tanpa membuat alias Python atau mengubah PATH permanen; binding salah ditahan.
- Tesseract 5.5.5 beserta 31 paket native dari solver conda-forge, OpenCV 4.14.0.94, NumPy 2.5.5, model terpin dan inventaris lisensi/hash. Pillow tidak masuk runtime kandidat. Restore baru lulus: SHA256 arsip diperiksa sebelum hook instalasi, 261 berkas native dan empat model/konfigurasi cocok; 62 pemberitahuan lisensi disimpan dengan byte asli.
- OCR Gunungkidul halaman 83 dengan dependensi baru: 6/6 pasangan unit/nilai terpilih tepat; 216 kata, 103 mapped, 113 held. Ini bukan akurasi seluruh halaman atau pengesahan indikator/tahun.
- Hubungan resmi Renja Yogyakarta 2026 → Perda Kota Yogyakarta 4/2024 RPJPD dibuktikan melalui API arsip terautentikasi: 1/1 referensi independen terpilih tepat, 17.448 fragmen nyata, sembilan relasi dengan hanya satu dinilai independen. Satu tes/25 assertion; missing/foreign/tampered target dan preservasi sumber lulus.
- Backup dapat memakai disk filesystem lokal yang disetujui; observasi kapasitas khusus admin memakai kuota existing, tidak membuat namespace saat GET atau menghapus bukti. Restore original/catalogue tetap diverifikasi hash.
- Perbaikan nyata mobile: kontrol file/select arsip sebelumnya memperlebar viewport 390 → 455 px. CSS komponen diperbaiki tanpa menyembunyikan overflow atau melonggarkan assertion. Manifest menjadi 49 berkas/36 penulisan sumber; bukti 48 berkas sebelumnya tetap disimpan.
- Pengujian browser menghitung kartu hanya dalam daftar sumber. Fixture rollback November memakai payload immutable yang benar dan tetap membuktikan penolakan tree produk yang lebih baru. Kontrak produksi dan manifest historis tidak dilonggarkan.

## Qualification

| Bukti | Hasil |
|---|---|
| SEC 47532495773 | PASS Linux 300 tes/2.195 assertion; Windows 300 tes/2.188 assertion, satu POSIX skip; frontend 138/138; audit lock dan asset check PASS |
| Staging paket saat ini | PASS kedua OS, 49 berkas/36 penulisan, rollback dan recovery child terputus; bukan bukti power-loss produksi |
| Renja 47530905004 / raster 47530905094 | PASS cakupan representatif existing; unsupported HOLD dipertahankan |
| Browser arsip 47531806741 | PASS Metro 8.954 / Sumedang 14.534 fragmen, upload/download SHA, replay, backup/restore, CSRF, role/public-path, mobile; Seccomp-BPF dan isolasi proses diamati langsung |
| R88 47532499504 | PASS desktop dan mobile 390 px sesudah perbaikan |
| Windows safety 47532499496 | PASS, termasuk rollback/apply/idempotence/drift dan penolakan tree baru untuk manifest historis |
| Owner read-only | 49/49 terekonsiliasi: 21 penambahan, 15 penggantian, 11 target match, dua Composer match, nol drift tidak dikenal |

Receipt terstruktur: `ci-receipt.json`, `owner-parity49.json`, dan closure canonical. Hasil awal yang gagal dijelaskan; log mentah lokal dipertahankan tanpa dimasukkan ke Git. Local runtime/browser acceptance pemilik: **NOT_RUN**, tidak diklaim PASS.

## Hambatan dan tindakan berikutnya

1. **EXTERNAL_PACKAGE_SECURITY_HOLD:** Poppler 26.09 hanya untuk QA dokumen terpin. Distribusi Windows berperbaikan keamanan yang terverifikasi belum tersedia pada penerbit yang diperiksa. Alternatif siap pakai PDFium 5.15.2 telah diuji singkat: tujuh pasangan, hanya 1/6 terpilih tepat. Kandidat tidak diintegrasikan, tidak dituning mengikuti referensi, dan tidak menjadi implementasi produk paralel. Dapatkan paket fixed yang dipelihara atau pengganti yang benar-benar lulus, lalu ulang hanya scope renderer terdampak.
2. Kebijakan pemilik masih diperlukan untuk worker, root privat/NTFS effective ACL, kuota/warning, retensi/JRA/legal hold, pemindaian malware/privacy, tujuan backup independen terenkripsi, serta restore drill. Rekomendasi terkonsolidasi ada di `docs/acceptance/pi-document-archive-operational-gates-v1.md`. Antivirus aktif bukan bukti dokumen sudah dipindai; disk lokal berbeda bukan DR independen.
3. Setelah keamanan dan kebijakan terpenuhi, lakukan staging dan acceptance terproteksi hanya sesuai persetujuan eksplisit, dengan pemeriksaan ulang parity sebelum penulisan.

M01 **CLOSED**; M02–M05 **PARTIAL**; M09 **BLOCKED**. Tidak ada milestone baru ditutup. Dari 15 kelompok canonical: satu CLOSED, 13 PARTIAL, satu BLOCKED; 6,67% hanya rasio kelompok yang ditutup, **bukan persentase penyelesaian aplikasi**. Bobot progres agregat belum disahkan. `LEGAL_HARMONIZATION=NOT_ASSESSED`, numeric admission 0 / `NUMERIC_COMPARISON=BLOCKED`, `PRODUCTION_ADMISSION=DENIED`; tidak ada keputusan reviewer fiktif.

Runtime asli tidak diubah atau dinyalakan. Port 8820 tidak memiliki listener pada observasi; identitas worker tidak dapat disimpulkan. Database, akun, APP_KEY, konfigurasi/environment, launcher, bridge, arsip dan backup terlindungi tetap dipertahankan. Tidak ada perubahan ACL, migrasi produksi, aktivasi fitur, instalasi global atau pengeluaran layanan.

Kuota terakhir saat menyusun laporan: **24% tersisa dari jendela 300 menit**. Batas hardstop 5% belum tercapai. Tahap source/QA mandiri selesai; kelanjutan operasional masih tertahan keamanan eksternal dan keputusan/persetujuan pemilik. Jangan menganggap laporan ini sebagai izin deployment atau melanjutkan otomatis setelah reset kuota.

## Koreksi terakhir sebelum handoff

Ending product source: `7f91d875a8bbdad7c663b82a1b44ea4cc39708e2`. Tes reproduksi menunjukkan adapter Laravel dapat membuat root filesystem sebelum guard observasi. Perbaikan memakai opsi existing lazy_root_creation pada adapter on-demand tanpa mengubah konfigurasi/disk terdaftar. Windows terbaru:301 tes/2190 assertion, satu POSIX skip PASS; manifest49 berkas diperbarui. CI source terakhir harus diperiksa pada PR81; hasil300tes sebelumnya adalah historis. Kuota terakhir teramati14%, belum mencapai hardstop5%. Tidak memulai fitur baru; selesaikan pengamanan/CI/report saja.

## Hasil CI koreksi terakhir

Source24e5ad9a: SEC47533264386 PASS Linux301tes/2197assertion, Windows301tes/2190assertion dengan satu POSIXskip; staging49berkas/36penulisan, rollback dan recovery child terputus PASS kedua OS. Browser47533264395 PASS dengan Seccomp/isolasi proses diamati. Launcher historis47533268287 masih berjalan saat checkpoint; jangan menganggap seluruh check HEAD akhir sudah PASS. Commit sesudahnya hanya dokumentasi hasil ini, tanpa perubahan kode produk.
