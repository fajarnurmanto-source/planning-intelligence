# Planning Intelligence — Master roadmap frontend
**31 Desember 2026 · Proposal kanonik frontend, tidak mengubah roadmap/capsule aplikasi.**
M15 tetap aktif; M01–M14 mempertahankan lingkup closure historis, production admission DENIED. Seluruh HOLD tetap berlaku. Tidak ada downgrade target.

## Target produk
PI adalah ruang kerja perencanaan pembangunan yang intuitif bagi orang awam dan profesional, bukan dashboard bagi pengembang. Lima pilar wajib: Human-Centric Planning Workflow, Premium Visual Experience, Unified Product Architecture, Intelligent Interaction, Enterprise-Grade Functionality. Definisi dan gate asli ada di baseline/M15_PRODUCT_MANDATE.json; semua gate G01–G08 tetap NOT_RUN untuk paket ini.

## Urutan transformasi (FE01–FE10, bagian dari M15, bukan milestone baru)
| ID | Sasaran dan keluaran | Syarat masuk / selesai |
|---|---|---|
| FE01 | Rekonsiliasi sumber aktual: inventory, route, template, navigasi, layanan, peran, status dan kontrak data; setiap item memiliki disposition | Audit lokal selesai, review item dinamis dan unresolved, verifikasi registry dan halaman aktual, tetapkan baseline G01 |
| FE02 | Arsitektur informasi dan shell tunggal, URL kompatibel, pemisahan sidebar dari tahapan kerja; klasifikasi tiap kemampuan | Peta migrasi terverifikasi; tidak ada akses yang diperluas; pemilik menyetujui prototipe |
| FE03 | Identitas kajian dan konteks persisten, katalog wilayah berjenjang dengan pencarian nama, pemilihan tahun, banyak kajian dalam konteks sama | Uji penyimpanan, dua kajian wilayah/tahun sama, isolasi, concurrency, error; reuse storage hanya setelah kontrak dibuktikan; jangan mengubah database tanpa persetujuan |
| FE04 | Design system premium: grid, tipografi, kontras, ikon, navigasi, responsive, loading/empty/error, tabel dan komponen interaktif | Screenshot browser aktual desktop/tablet/mobile, aksesibilitas, review pemilik |
| FE05 | Data dan Bukti: katalog, pencarian, dokumen, regulasi, sumber statistik, asal bukti dan detail | G01/G05/G06; periksa hak akses, pagination, unduh yang dibenarkan, cakupan pencarian |
| FE06 | Analisis Pembangunan: statistik, indikator, tren, forecast, SAE, spasial, ketimpangan, AI naratif dan grafik/peta interaktif | Perbandingan keluaran existing engine, uncertainty dan HOLD; G03/G05 |
| FE07 | Evaluasi, rekomendasi, penelaahan, laporan terintegrasi dalam shell; narasi/diagram/dokumen, alternatif, ekspor yang valid | Uji reviewer, bukti, target–realisasi, semantic/fiskal HOLD, output terotorisasi |
| FE08 | Pengaturan admin terpisah, keamanan server-side, status layanan manusiawi, akses teknis tanpa menu di pengguna | Uji anonymous, viewer, analyst, reviewer dan admin sesuai role nyata, CSRF, tenant, dokumen, ekspor, AI, BPS; G06 |
| FE09 | Integrasi end-to-end dua mode: guided dan professional; parity seluruh M01–M14, browser, konkurensi, regresi, kinerja | Selesaikan G01–G06; tidak hapus legacy sebelum parity terbukti; owner usability review |
| FE10 | Product acceptance dan closure M15 yang sah | G07 benchmark independen, reviewer/export, portability, licensing, deployment, market evidence; G08 persetujuan eksplisit pemilik. Tidak ada promosi otomatis. |

## Stop rules
Jangan mengejar jumlah paket. Jangan menambah shell kedua, menu teknis, dashboard prototype, jalur link keluar yang mengubah pengalaman kerja, atau engine baru yang menduplikasi kemampuan. Jangan menghapus endpoint existing untuk merapikan UI. Jangan menerapkan perubahan DB, Git, kredensial, roadmap atau capsule melalui paket audit. Jika hasil audit berbeda dari R3, petakan delta sebelum perubahan. Setiap migrasi memerlukan input/output, auth, state, failure handling dan evidence parity, bukan hanya tautan.
