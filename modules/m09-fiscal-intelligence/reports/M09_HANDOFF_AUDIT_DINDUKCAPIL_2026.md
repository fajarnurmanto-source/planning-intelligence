# Handoff & Audit Akhir — Modul M09 (`m09-fiscal-intelligence`)

**Irisan Fiskal:** Dinas Kependudukan dan Pencatatan Sipil Kota Yogyakarta (`2.12.0.00.0.00.01.0000`)  
**Tahun Anggaran:** 2026 | **Program:** `2.12.01` | **Kegiatan:** `2.12.01.2.01` | **Mata Uang:** `IDR`  
**Direktori Modul:** `D:\Research\PlanningIntelligence\planning-intelligence-v0.0-starter\planning-intelligence-v0.0\modules\m09-fiscal-intelligence`  
**Laporan Validasi Acuan:** `reports/m09-staging-validation-20261218T014457Z.json`

---

## 1. Status Guardrail & Protokol (*Fail-Closed*)

| Parameter | Nilai |
|---|---|
| `status` | `PASS_UNADMITTED` |
| `qualified` | `false` |
| `numeric_admission` | `0` |
| `production_admission` | `DENIED` |
| `operational_status` | `OPERATIONAL_HOLD` |
| `counted_gate` | `CLOSED` |
| `frozen_protocol` | `CB22-v1.0` |
| `validate-m09-staging.py` | Exit code `0` (`5` file, `26` rekaman, `11` *reconciled keys*, `0` error, `0` warning) |
| `tests/test_m09_gate.py` | **10/10 OK** (`0.059s`, exit code `0`) |
| `SHA256SUMS.txt` | `0` mismatch / `0` missing |

---

## 2. Inventaris Dokumen Sumber (`staging/sources/`)

| Tahap / Jenis | File | Tanggal Laporan / Pengundangan | SHA-256 | Status di Checklist |
|---|---|---|---|---|
| `APBD` | `perda_11_2025_apbd_2026.pdf` (14.754.381 bytes, 1.388 hal.) | `2025-12-29` | `f1b0656bfc594abbaec954be2a3f7c2294827f526920b4578e4fb9befe8d346e` | Terisi (`detail`, `qualified: false`) |
| `DPA` | `dpa_murni_2026_dukcapil.pdf` | `2025-12-30` | `9a1846a51f2d4a06aaccf770f3be153028d2669edc036106a1f623536afe7e49` | Terisi (`detail`, `qualified: false`) |
| `SHS/SBU` | `kepwal_437_2025_shs_2026.pdf` | TA 2026 | `b83d23e8ad79da541bdb07d23b04cf41a10c79dc9f745fdeade024c14739dddf` | Terisi (`qualified: false`) |
| `KUA-PPAS` | — | — | — | `null` (`qualified: false`) |
| `RKA` | — | — | — | `null` (`qualified: false`) |
| `REALISASI` | — | — | — | `null` (`qualified: false`) |

---

## 3. Artefak Tervalidasi di `staging/`

| File Staging | Tier | Rekaman | SHA-256 |
|---|---|---:|---|
| `aggregate/dpa_murni_2026_dukcapil_aggregate.json` | `aggregate` | 3 | `686fa4201a3d78336a7d920eb0afe0b8ccbb14868b5f3f2ac29db17cf823380e` |
| `aggregate/perda_11_2025_apbd_2026_dukcapil_aggregate.json` | `aggregate` | 3 | `6694a190cd5b259c3c7c0c741f1c765ae47434a2d95267133a4a70441b6b20fa` |
| `detail/dpa_murni_2026_dukcapil_detail.json` | `detail` | 8 | `d217201f2ee5e58b233d0d4bc7b7e80e2e29d84edda1bc59cece5d09aa31e56e` |
| `detail/perda_11_2025_apbd_2026_dukcapil_detail.json` | `detail` | 8 | `248e7a98c384fde06636597b06b051fac314fb57815ecd3bb08552357f373709` |
| `cost-units/kepwal_437_2025_shs_2026.json` | `cost-units` | 4 | `35398ba45ca4311e19ffcb4d237c5bd22191a715b9d4b292215c38309c6e2bda` |

---

## 4. Hasil Rekonsiliasi CHK-02 (`APBD` → `DPA`)

### A. Tier `aggregate`

| Cakupan | Nominal (IDR) | Rujukan Perda No. 11/2025 | Status |
|---|---:|---|---|
| SKPD `2.12.0.00.0.00.01.0000` | `7.654.611.500,00` (Operasi `7.479.924.000,00` + Modal `174.687.500,00`) | hal. ~18 | Cocok |
| Program `2.12.01` | `5.925.876.000,00` (Operasi `5.874.188.500,00` + Modal `51.687.500,00`) | hal. ~1266 & ~1334 | Cocok |
| Kegiatan `2.12.01.2.01` | `9.855.000,00` | hal. 227–228 | Cocok |

### B. Tier `detail` — Kegiatan `2.12.01.2.01` (rekening `5.1` / `5.1.02`, hal. 227–228)

| Kode Subkegiatan | Uraian Singkat | Nominal (IDR) |
|---|---|---:|
| `2.12.01.2.01.0001` | Penyusunan Dokumen Perencanaan Perangkat Daerah | `2.520.000,00` |
| `2.12.01.2.01.0002` | Koordinasi dan Penyusunan Dokumen RKA-SKPD | `320.000,00` |
| `2.12.01.2.01.0003` | Koordinasi dan Penyusunan Dokumen Perubahan RKA-SKPD | `320.000,00` |
| `2.12.01.2.01.0004` | Koordinasi dan Penyusunan DPA-SKPD | `320.000,00` |
| `2.12.01.2.01.0005` | Koordinasi dan Penyusunan Perubahan DPA-SKPD | `320.000,00` |
| `2.12.01.2.01.0006` | Koordinasi dan Penyusunan Laporan Capaian Kinerja dan Ikhtisar Realisasi Kinerja SKPD | `4.645.000,00` |
| `2.12.01.2.01.0007` | Evaluasi Kinerja Perangkat Daerah | `750.000,00` |
| `2.12.01.2.01.0010` | Pelaksanaan Forum Perangkat Daerah | `660.000,00` |
| **Total 8 Subkegiatan** | **Cocok persis dengan `aggregate` Kegiatan `2.12.01.2.01`** | **`9.855.000,00`** |

---

## 5. Checksum Paket Bukti Akhir (`archives/`)

* **File Arsip:** `archives/m09-evidence-bundle-20261218T014529Z.zip` (`4.027 bytes`)
* **SHA-256 Arsip:** `48becb36674a300254ebefcc941114f009f221ca45a1ae6f1f16e8ffb7c5ceb5`
* **Verifikasi Ekstraksi Sementara:** `3/3 [OK]`, `0` mismatch/missing

| Isi `BUNDLE_SHA256SUMS.txt` | SHA-256 |
|---|---|
| `m09-manifest.json` | `cbd247f3e4d8e9024dc4dc875fc81eb1bf4475873639ef2f099fdb97c28ccbc4` |
| `checklist-dindukcapil-2026-2.12.01.json` | `500cd8323ab76fd772b0339121d7de63cdd42887222a773a39c55ea2a4e12dcd` |
| `m09-staging-validation-20261218T014457Z.json` | `2fce376e552ed0571d44985be5bbb4382fedffb3013ab4eec11f4ec13e94c478` |

---

## 6. Sisa Pekerjaan Sebelum Pembukaan Gate

1. Lengkapi dokumen resmi `KUA-PPAS`, `RKA`, dan `REALISASI` (LRA) TA 2026 untuk Dindukcapil Kota Yogyakarta jika sudah tersedia di portal resmi.
2. Seluruh 8 butir `governance_gates` pada `qualification-drafts/checklist-dindukcapil-2026-2.12.01.json` tetap `false` hingga audit independen dan verifikasi tata kelola selesai.
