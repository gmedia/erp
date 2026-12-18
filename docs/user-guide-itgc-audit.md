# Panduan: Bukti Audit ITGC 5-Kontrol (ITGC Audit Evidence)

> Panduan ini mencakup halaman **Bukti Audit ITGC** (`/itgc-audit`): paket bukti audit
> ITGC lima kontrol untuk kebutuhan KAP Big-4, verifikasi manifest SHA-256, unduhan arsip
> ZIP, serta tata kelola akses dan periode. Seluruh contoh memakai placeholder netral
> (`perusahaan.contoh`, `admin@example.com`).

## Gambaran Umum

Halaman **Bukti Audit ITGC** (`/itgc-audit`) menghasilkan dan menampilkan paket bukti audit
ITGC lima kontrol dalam satu arsip ZIP terverifikasi. Setiap paket terikat pada satu
perusahaan aktif dan satu tahun fiskal, dengan rentang periode yang dapat dibatasi secara
opsional. Paket menyimpan ringkasan lima kontrol pada `controls_summary_json`, digest
manifest `manifest_sha256`, ukuran arsip, status pemrosesan, dan waktu pembuatan.

Setiap arsip ZIP berisi lima berkas bukti (CSV/JSON) ditambah `manifest.json`. Manifest
mencatat ukuran dan hash SHA-256 setiap berkas, ringkasan status kelima kontrol, serta
identitas perusahaan, tahun fiskal, dan periode. Nilai `manifest_sha256` pada paket adalah
hash SHA-256 dari `manifest.json`, sehingga keutuhan arsip dapat diverifikasi secara
independen di luar aplikasi.

URL publik paket selalu memakai **ULID** (`ulid`), bukan ID numerik. Endpoint detail,
unduh, dan hapus memakai ULID; permintaan dengan ID numerik ditolak.

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `itgc_audit` | Membuka halaman `/itgc-audit`, membaca daftar dan detail paket |
| `itgc_audit.generate` | Membuat paket bukti audit ITGC baru |
| `itgc_audit.export` | Mengunduh arsip ZIP paket bukti |
| `itgc_audit.delete` | Menghapus paket bukti beserta arsip ZIP tersimpan |

Semua query dan aksi dibatasi pada **perusahaan aktif** (`X-Company-Id`). Paket milik
perusahaan lain ditolak dengan 403 `company.scope_forbidden`. Berkas ZIP disimpan pada disk
privat (`ExportStorage::privateDiskName()`), bukan disk publik, dan respons unduhan memakai
`Cache-Control: private, no-store`.

## Menu & Navigasi

| Menu | URL | Ikon | Fungsi |
|---|---|---|---|
| ITGC Audit Evidence / Bukti Audit ITGC | `/itgc-audit` | `ShieldCheck` | Ringkasan lima kontrol, daftar paket bukti, pembuatan paket, detail, unduh, dan hapus |

Menu dimuat secara modular melalui `database/seeders/menus/itgc-audit.php` dengan nama
`itgc-audit`. Terjemahan label menu tersedia di `lang/en/itgc-audit.json` dan
`lang/id/itgc-audit.json` (`menu.itgc-audit`).

## Antarmuka Halaman

1. **Header halaman** menampilkan judul, deskripsi, tombol **Refresh / Muat Ulang**, dan
   tombol utama **Generate Evidence Package / Buat Paket Bukti** (hanya tampil bila pengguna
   memiliki izin `itgc_audit.generate`).
2. **Ringkasan 5-Kontrol Big-4** (`data-testid="itgc-audit-controls-grid"`) menampilkan lima
   kartu kontrol dari paket terbaru atau paket yang sedang dipilih. Setiap kartu memuat kode
   kontrol, nama, deskripsi, badge status (`Pass`/`Lulus` atau `Warning`/`Peringatan`), dan
   jumlah temuan (`tabular-nums`, rata kanan). Baris ringkasan di atas grid menampilkan kode
   paket serta jumlah kontrol lulus/peringatan.
3. **Tabel Paket Bukti** (`data-testid="itgc-audit-packages-table"`) menampilkan kolom:
   kode paket, periode (`period_start` – `period_end`), status, pengecualian/konflik SoD,
   digest SHA-256 manifest (terpotong `font-mono`, nilai penuh pada tooltip dan dialog
   detail), ukuran arsip (`tabular-nums`, rata kanan), waktu pembuatan, dan menu aksi baris.
4. **Menu aksi baris** menyediakan **View** untuk membuka dialog detail, **Download ZIP**
   (bila berstatus `completed` dan pengguna memiliki `itgc_audit.export`), serta **Delete**
   (bila pengguna memiliki `itgc_audit.delete`) dengan dialog konfirmasi.
5. **Dialog Generate Package** (`data-testid="itgc-audit-generate-dialog"`) mengambil daftar
   tahun fiskal dari `GET /api/fiscal-years`, menampilkan pilihan `fiscal_year_id`, serta dua
   input tanggal opsional (`period_start` dan `period_end`, format `yyyy-MM-dd`). Bila tanggal
   dikosongkan, backend memakai tanggal mulai dan akhir tahun fiskal terpilih.
6. **Dialog Detail Paket** (`data-testid="itgc-audit-detail-dialog"`) memuat detail paket
   melalui `GET /api/itgc-audit/{ulid}` dan menampilkan metadata paket, digest SHA-256 penuh,
   ringkasan lima kontrol, serta rincian **5-Rule SoD Conflict Matrix**.

Pada viewport mobile `390x844`, tabel berubah menjadi daftar kartu (`mobile-card-list`)
sehingga tidak terjadi overflow horizontal pada halaman. Angka tetap memakai `tabular-nums`
dan rata kanan.

## Membuat Paket Bukti

1. Klik **Generate Evidence Package / Buat Paket Bukti**.
2. Pilih **Tahun Fiskal** (`fiscal_year_id`). Sistem memilih tahun fiskal yang disarankan
   secara otomatis bila tersedia.
3. Isi **Tanggal Mulai Periode** dan **Tanggal Akhir Periode** bila ingin membatasi periode
   lebih sempit dari tahun fiskal. Keduanya opsional.
4. Klik **Generate Package / Buat Paket**. Permintaan dikirim ke
   `POST /api/itgc-audit/generate` dengan payload:

```json
{
    "fiscal_year_id": 1,
    "period_start": "2026-01-01",
    "period_end": "2026-12-31"
}
```

Bila tanggal akhir lebih awal daripada tanggal mulai, backend mengembalikan 422
`itgc_audit.period_end_before_start` dan dialog menampilkan pesan validasi. Setelah berhasil,
paket berstatus `completed` muncul di daftar, kartu ringkasan lima kontrol diperbarui, dan
arsip ZIP dapat diunduh.

## Lima Kontrol ITGC

| Kode | Nama | Cakupan bukti |
|---|---|---|
| `AC-01` | User Access & Privilege Matrix / Matriks Akses Pengguna & Hak Istimewa | Matriks akses karyawan per perusahaan dan cabang; menandai karyawan berhenti yang masih memiliki token/sesi aktif. |
| `AC-02` | 5-Rule SoD Conflict Matrix / Matriks Konflik SoD 5 Aturan | Konflik pemisahan tugas berdasarkan lima pasangan aturan faktual, termasuk izin efektif dari keanggotaan `ApprovalFlowStep`. |
| `CM-01` | Journal Sequence & Override Integrity / Integritas Urutan & Override Jurnal | Kesetaraan saldo debit/kredit multi-buku, mutasi baris jurnal pasca-posting, celah urutan `JV-YYYY-NNNNN`, dan nomor ganda. |
| `OP-01` | Period Close & Extension Lock Integrity / Integritas Kunci Tutup Periode & Ekstensi | Kepatuhan cutoff periode tertutup, termasuk jurnal yang diposting setelah periode ditutup dan dampak lintas buku statutori/ekstensi. |
| `BC-01` | Backup, Health & Archive Integrity / Integritas Cadangan, Kesehatan & Arsip | Jejak audit keamanan terbatas pengguna perusahaan aktif dan cuplikan kesehatan sistem (`system_health`). |

Status setiap kontrol adalah `pass` atau `warning`. Jumlah temuan (`findings_count`)
ditampilkan pada kartu ringkasan dan dialog detail.

### AC-02: 5-Rule SoD Conflict Matrix

AC-02 mengevaluasi lima pasangan aturan faktual berikut:

| Kode aturan | Konflik |
|---|---|
| `SOD-P2P-01` | Pemeliharaan master vendor (`supplier.create`/`supplier.edit`) bentrok dengan persetujuan pembayaran atau pencairan utang (`ap_payment.create`/`ap_payment.edit`/`ap_disbursement_batches.approve`). |
| `SOD-P2P-02` | Persetujuan varians tagihan pemasok (`supplier_bill.approve_match_variance`) bentrok dengan pembelian, penerimaan barang, atau pembuatan tagihan (`purchase_order.create`/`goods_receipt.create`/`supplier_bill.create`). |
| `SOD-R2R-01` | Pembuatan/perubahan jurnal (`journal_entry.create`/`journal_entry.edit`) bentrok dengan tutup periode atau perubahan jurnal posting (`period_closing.edit`/`posting_journal.edit`). |
| `SOD-O2C-01` | Override batas kredit (`sales_order.override_credit`) bentrok dengan pembuatan pesanan penjualan atau kuitansi piutang (`sales_order.create`/`ar_receipt.create`). |
| `SOD-MFG-01` | Pembuatan pesanan produksi (`production_order.create`) bentrok dengan pelepasan pesanan produksi (`production_order.release`). |

Izin efektif karyawan mencakup izin langsung dan izin yang melekat pada keanggotaan langkah
alur persetujuan aktif (mis. approver `SupplierBill` atau `ApDisbursementBatch`). Baris
konflik terperinci per karyawan tersedia di `ac-02-sod-conflicts.csv` dalam arsip ZIP.

## Isi Arsip ZIP

| Berkas | Format | Isi |
|---|---|---|
| `ac-01-access-matrix.csv` | CSV | Matriks akses karyawan dan indikator sesi aktif karyawan berhenti |
| `ac-02-sod-conflicts.csv` | CSV | Daftar konflik SoD per karyawan dan kode aturan |
| `cm-01-journal-integrity.json` | JSON | Analisis keseimbangan, mutasi pasca-posting, dan celah urutan per buku |
| `op-01-period-cutoff.json` | JSON | Daftar penutupan periode dan pelanggaran cutoff |
| `bc-01-security-health.json` | JSON | Ringkasan log keamanan dan cuplikan kesehatan sistem |
| `manifest.json` | JSON | Manifest kanonik berisi metadata paket, ringkasan kontrol, ukuran, dan SHA-256 setiap berkas |

Seluruh sel CSV disanitasi melalui `SpreadsheetArchiveGuard::sanitizeCellString()` untuk
menetralkan formula injection. Arsip tidak pernah memuat hash password, token akses, secret
2FA, maupun nomor identitas/telepon mentah.

## Verifikasi Manifest SHA-256

Nilai `manifest_sha256` ditampilkan terpotong pada tabel paket, nilai penuhnya tersedia pada
tooltip, dialog detail, dan respons API `GET /api/itgc-audit/{ulid}`.

Langkah verifikasi setelah mengunduh ZIP:

1. Ekstrak arsip ZIP ke direktori kerja.
2. Hitung hash SHA-256 dari `manifest.json`:
   - Linux/macOS: `sha256sum manifest.json` atau `shasum -a 256 manifest.json`
   - Windows PowerShell: `Get-FileHash manifest.json -Algorithm SHA256`
   - Windows CMD: `certutil -hashfile manifest.json SHA256`
3. Bandingkan hasil hash dengan nilai `manifest_sha256` pada halaman/detail paket atau API.
4. Opsional, verifikasi setiap berkas bukti terhadap entri `files` di `manifest.json`:

```bash
python3 - <<'PY'
import hashlib, json
from pathlib import Path

manifest_bytes = Path("manifest.json").read_bytes()
manifest = json.loads(manifest_bytes)
print("manifest:", hashlib.sha256(manifest_bytes).hexdigest())
for item in manifest["files"]:
    data = Path(item["name"]).read_bytes()
    assert len(data) == item["size_bytes"], item["name"]
    assert hashlib.sha256(data).hexdigest() == item["sha256"], item["name"]
print("all evidence files verified")
PY
```

Manifest disusun sebagai JSON kanonik (kunci diurutkan rekursif) sehingga hash deterministik
untuk isi yang sama.

## Ringkasan API

| Method | Path | Izin | Keterangan |
|---|---|---|---|
| `GET` | `/api/itgc-audit` | `itgc_audit` | Daftar paket (paginated; filter `fiscal_year_id`, `status`) |
| `GET` | `/api/itgc-audit/{ulid}` | `itgc_audit` | Detail paket berdasarkan ULID |
| `POST` | `/api/itgc-audit/generate` | `itgc_audit.generate` | Membuat paket bukti baru |
| `GET` | `/api/itgc-audit/{ulid}/download` | `itgc_audit.export` | Mengunduh arsip ZIP (`{package_code}.zip`) |
| `DELETE` | `/api/itgc-audit/{ulid}` | `itgc_audit.delete` | Menghapus paket dan arsip ZIP tersimpan |

## Kode Kesalahan Umum

| Kode | HTTP | Arti |
|---|---|---|
| `itgc_audit.period_end_before_start` | 422 | Tanggal akhir periode sebelum tanggal mulai periode |
| `itgc_audit.archive_not_ready` | 422 | Paket belum berstatus `completed` atau berkas arsip tidak tersedia |
| `itgc_audit.package_not_found` | 404 | Paket tidak ditemukan pada perusahaan aktif |
| `company.scope_forbidden` | 403 | Paket milik perusahaan lain |
| `permission.denied` | 403 | Pengguna tidak memiliki izin untuk aksi tersebut |

## Data Demo & On-Premise

Seeder modular `database/seeders/demo/itgc-audit.php` membuat minimal satu paket bukti
berstatus `completed` untuk perusahaan default dan tahun fiskal terbaru pada lingkungan
non-produksi. Seeder bersifat idempoten: bila paket `completed` untuk perusahaan dan tahun
fiskal tersebut sudah ada, tidak ada paket baru yang dibuat. Pada lingkungan produksi seeder
tidak melakukan apa pun.

ERP ini dirancang untuk pemasangan on-premise multi-perusahaan. Nama perusahaan, domain,
logo, dan identitas organisasi diambil dari konfigurasi/data (`Setting`, `config('app.name')`,
`.env`), bukan ditulis tetap di kode. Gunakan placeholder netral seperti `perusahaan.contoh`
dan `admin@example.com` pada dokumentasi atau pengujian.
