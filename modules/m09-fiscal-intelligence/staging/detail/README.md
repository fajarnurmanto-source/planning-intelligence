# Staging Tier: Detail

Simpan **hanya** artefak rincian tingkat subkegiatan/rekening/transaksi yang kompatibel di direktori ini.
- Wajib mencantumkan `granularity_tier = "detail"`.
- Seluruh dokumen pada rantai `KUA-PPAS -> RKA -> APBD -> DPA -> REALISASI` harus menggunakan hierarki kode (`skpd_code`, `program_code`, `activity_code`, `subactivity_code`, `account_code`) yang konsisten.
- Validator `scripts/validate-m09-staging.py` akan gagal tertutup (*fail-closed*, exit code `2`) jika ditemukan tier selain `detail` di sini.
