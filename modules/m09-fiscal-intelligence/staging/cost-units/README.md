# Staging Tier: Cost Units

Simpan referensi standar biaya / harga satuan (mis. SSH/SBU/HSPK/ASB) yang telah dilengkapi metadata `fiscal_year`, `source_file`, dan `source_sha256` di direktori ini.
- Wajib menggunakan `granularity_tier = "cost-units"`.
- Direktori ini terpisah dari `aggregate` dan `detail` untuk mencegah substitusi lintas tier.
