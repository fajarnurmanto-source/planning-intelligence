# Paket Instalasi M09 v2.0 (Fiscal Intelligence) — Planning Intelligence (PI)

Paket ini menyiapkan ruang kerja terisolasi, *preflight checker* berbasis checksum, *fail-closed rulepack & staging validator*, serta *test suite* untuk modul **M09 (Fiscal Intelligence)** pada **Planning Intelligence (PI)**.

## Status Tata Kelola & Guardrails (Fail-Closed)
- **Status Modul:** `BLOCKED` | **Operational Hold:** `OPERATIONAL_HOLD`
- **Protokol Beku:** `CB22-v1.0` | **Konfigurasi Kanonis:** `CB22_9` (tetap steril/tidak disentuh)
- **Counted Gate:** `CLOSED`
- **Admitted Flags:** `numeric_admission: 0`, `production_admission: DENIED`, `legal_applicability: NOT_ASSESSED`
- **Baseline Audit Head:** `1bdc901ecabdf09ec66a59a1d319e3a2db5611d2`
- **Baseline M07 Dilindungi:** `PI_M07_Protected_Final_Closure.zip` (`1d14ba03372a2474fcac435244f9769ffdc58c0a335a6c9cdd8ffbaecc3bd8f6`) dan folder `M07_CLOSURE_bc31dc6b176941d1a3720d3ffcd81f5e`
- **Dilarang / Tidak Dilakukan oleh Paket Ini:** migrasi/reset database, mutasi `.env`/`APP_KEY`/kredensial, *scheduler* / *daily monitoring*, API berbayar, operasi git destruktif (`reset`/`clean`/`pull`/`add-all`), otorisasi retroaktif, mutasi artefak historis **M01–M08**, dan substitusi *aggregate-to-detail*.

## Isi Paket
```text
m09-install-package-v2/
├── m09-manifest.json                           # Manifes & guardrail CB22-v1.0 / M07
├── SHA256SUMS.txt                              # Checksum SHA-256 seluruh file paket
├── install-m09.ps1                             # Installer PowerShell (-WhatIf, -VerifyOnly, -Rollback)
├── scripts/
│   ├── verify-m09-preflight.ps1                # Preflight read-only (checksum, M07, git, runtime)
│   ├── verify-m09-install.ps1                  # Verifikasi pasca-instalasi + unit test Python
│   └── validate-m09-staging.py                 # Validator Python (stdlib) anti-substitusi & CHK-01..06
├── rulepack/
│   ├── m09-rulepack-v0.2.json                  # Aturan CHK-01 s.d. CHK-06 (fail-closed)
│   └── m09-staging-schema.json                 # JSON Schema kontrak rekaman staging
├── templates/
│   ├── source-qualification-checklist.json     # Checklist kualifikasi irisan fiskal & gate tata kelola
│   └── observed-receipt-template.json          # Template observed-receipt prospektif
├── staging/
│   ├── aggregate/README.md                     # Tier agregat/portal makro
│   ├── detail/README.md                        # Tier rincian subkegiatan/rekening/transaksi
│   └── cost-units/README.md                    # Tier referensi biaya satuan (SSH/SBU/HSPK/ASB)
└── tests/
    └── test_m09_gate.py                        # 10 unit test (unittest stdlib)
```

## Cara Penggunaan (Windows PowerShell)
Ekstrak `PI_M09_Package-v2.zip`, lalu buka PowerShell di dalam folder `m09-install-package-v2`.

1. **Preflight read-only (tanpa mengubah file apa pun):**
   ```powershell
   .\install-m09.ps1 -VerifyOnly
   ```
   Tambahkan `-SkipRuntimeProbe` jika server lokal `http://127.0.0.1:8820` sedang tidak dijalankan.

2. **Dry-run instalasi:**
   ```powershell
   .\install-m09.ps1 -WhatIf
   ```

3. **Instalasi ke ruang kerja terisolasi (`modules\m09-fiscal-intelligence`):**
   ```powershell
   .\install-m09.ps1
   ```
   Otomatis: memverifikasi `SHA256SUMS.txt`, memeriksa keberadaan *recovery* M07, mencatat metadata `.env` (tanpa membaca isi rahasia), membuat snapshot *backup* di `PI_Protected_Recovery\M09_INSTALL_BACKUP_<timestamp>`, menyalin paket, menulis `docs\acceptance\m09-fiscal-intelligence\observed-receipt-init.json`, dan menjalankan verifikasi pasca-instalasi.

4. **Rollback:**
   ```powershell
   .\install-m09.ps1 -Rollback
   ```

5. **Validasi file staging fiskal (opsional, read-only, Python 3):**
   ```powershell
   python .\scripts\validate-m09-staging.py --manifest .\m09-manifest.json --staging-dir .\staging
   ```
   Exit code `0` berarti struktur & rekonsiliasi lolos *tanpa* membuka `numeric_admission` (`0`) maupun `counted_gate` (`CLOSED`). Exit code `2` berarti ditolak (*fail-closed*).
   Catatan: format CSV menerima pemisah `,` maupun `;` dan UTF-8 (dengan/tanpa BOM).

## Watchpoint Integrasi (Sebelum Pengajuan Gate Review)
Mempertimbangkan kegagalan *workflow* integrasi dan pemulihan pada Desember 2026:
- Pastikan status integrasi *workspace* (`fiscal`, `planning`, `scan`, `amendment`) dan regresi *PDF job inventory/recovery* sudah diverifikasi.
- Pastikan kualifikasi nomenklatur resmi, *document successor*, serta *independent held-grid review* selesai secara prospektif.
- Jaga *canonical config* `CB22_9` tetap steril hingga audit independen serta penyelesaian etika dan kontrol retensi data tuntas.
