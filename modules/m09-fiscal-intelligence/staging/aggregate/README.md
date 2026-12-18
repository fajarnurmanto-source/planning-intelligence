# Staging Tier: Aggregate

Simpan **hanya** artefak ringkasan agregat/portal makro di direktori ini.
- Wajib mencantumkan `granularity_tier = "aggregate"`.
- **Dilarang** digunakan untuk menggantikan atau memvalidasi data rincian subkegiatan/transaksi (`detail`).
- Validator `scripts/validate-m09-staging.py` akan gagal tertutup (*fail-closed*, exit code `2`) jika ditemukan tier selain `aggregate` di sini.
