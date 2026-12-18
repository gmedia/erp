# Penjadwalan Kapasitas Terbatas (Finite CRP)

> Panduan ini mencakup halaman **Penjadwalan Kapasitas Terbatas** (`/finite-crp`):
> simulasi finite loading operasi routing per pusat kerja, pemeriksaan beban harian,
> penerapan jadwal ke perintah produksi, dan penghapusan run simulasi.

## Gambaran Umum

Halaman **Penjadwalan Kapasitas Terbatas** (`/finite-crp`) menjalankan simulasi *finite capacity
scheduling* / *Capacity Requirements Planning* (CRP) untuk perintah produksi berstatus `draft`,
`released`, dan `in_progress`. Mesin penjadwalan memuat operasi routing ke depan mulai dari tanggal
awal horizon dengan aturan dispatch **Earliest Due Date (EDD)**.

Setiap operasi dihitung dari `setup_minutes` ditambah `run_minutes_per_unit` dikali sisa kuantitas
perintah produksi. Operasi yang lebih panjang dari kapasitas harian pusat kerja dipecah menjadi
beberapa segmen harian (`segment_index` 1..K). Kapasitas efektif harian dihitung dari
`capacity_hours_per_day × 60 × efficiency_pct / 100`, dan hari non-kerja dilewati sesuai
`working_days_per_week`. Seluruh aritmetika kapasitas memakai BCMath sehingga utilisasi harian tidak
pernah melebihi `100.00%`.

Seluruh data dibatasi pada perusahaan aktif dan cabang pengguna. URL publik run memakai **ULID**,
bukan ID numerik.

## Alur Singkat

1. Buka menu **Penjadwalan Kapasitas Terbatas** untuk melihat kartu ringkasan dan daftar run.
2. Klik **Simulate Finite Schedule** untuk membuka dialog simulasi.
3. Isi **Horizon Start Date** dan **Horizon End Date** (`yyyy-MM-dd`), lalu pilih cabang bila perlu.
4. Klik **Run Simulation**; sistem memanggil `POST /api/finite-crp/simulate` dan membuat run
   berstatus `simulated`.
5. Klik **View** pada baris run untuk membuka dialog detail berisi segmen beban harian pusat kerja.
6. Periksa kolom tanggal, pusat kerja, perintah produksi, urutan operasi, segmen, menit dialokasikan,
   kapasitas harian, dan utilisasi (`tabular-nums`).
7. Klik **Apply Schedule** untuk menerapkan jadwal ke tanggal rencana perintah produksi, atau
   **Delete** untuk menghapus run simulasi yang tidak dipakai.

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `finite_crp` | Membuka halaman, membaca daftar run, dan melihat detail segmen |
| `finite_crp.create` | Menjalankan simulasi jadwal baru (`POST /api/finite-crp/simulate`) |
| `finite_crp.apply` | Menerapkan run simulasi ke tanggal rencana perintah produksi |
| `finite_crp.delete` | Menghapus run berstatus `simulated` |

Semua endpoint membatasi data pada **perusahaan aktif** dan cabang pengguna. Record milik perusahaan
lain dikembalikan sebagai 404 (`anti-oracle`), sedangkan permintaan lintas perusahaan dengan
`X-Company-Id` ditolak dengan 403 `company.scope_forbidden`. Tombol simulasi, terapkan, dan hapus
disembunyikan bila pengguna tidak memiliki izin terkait.

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| Finite Capacity Scheduling | `/finite-crp` | Ringkasan KPI, simulasi, daftar run, detail segmen, terapkan, dan hapus |

Halaman menampilkan empat kartu ringkasan:

- **Total Runs** — jumlah seluruh run pada perusahaan dan cakupan cabang pengguna.
- **Latest Status** — status run terbaru (`Simulated` atau `Applied`).
- **Work Centers Scheduled** — jumlah pusat kerja yang tercakup pada run terbaru.
- **Max Daily Utilization** — utilisasi harian tertinggi pada run terbaru, selalu `<= 100.00%`.

## Simulasi Penjadwalan

Dialog **Simulate Finite Schedule** memanggil `POST /api/finite-crp/simulate` dengan payload:

```json
{
    "horizon_start_date": "2026-03-02",
    "horizon_end_date": "2026-03-13",
    "branch_id": 1
}
```

- `horizon_start_date` dan `horizon_end_date` wajib berformat `yyyy-MM-dd` dan tanggal selesai harus
  sama atau setelah tanggal mulai. Horizon maksimum adalah **366 hari**.
- `branch_id` bersifat opsional; kosongkan untuk seluruh cabang yang boleh diakses pengguna.
- `dispatch_rule` default `edd`; `statuses` default `released` dan `in_progress` (perintah `draft`
  dapat disertakan lewat API).

Hasil simulasi berupa run dengan nomor unik `WCS-YYYYMMDD-XXXXXXXX` dan status `simulated`. Run
menyimpan ringkasan `summary_json` berisi total perintah, total segmen, total menit dialokasikan,
daftar pusat kerja, dan rentang tanggal rencana per perintah produksi.

## Detail & Penerapan

Dialog detail run (`GET /api/finite-crp/{ulid}`) menampilkan:

- **Status**, **Branch**, **Horizon**, **Dispatch Rule**, **Created**, **Applied**, dan
  **Total Allocated (min)**.
- Tabel **Daily Work Center Load Segments** dengan kolom `scheduled_date`, `work_center`,
  `production_order`, `operation_sequence`, `segment_index`, `allocated_minutes`,
  `work_center_daily_capacity_minutes`, dan `daily_utilization_pct`.

Tombol **Apply Schedule** memanggil `POST /api/finite-crp/{ulid}/apply`. Aksi ini mengubah status run
menjadi `applied`, mengisi `applied_at` dan `applied_by`, lalu memperbarui `planned_start_date` dan
`planned_end_date` perintah produksi berstatus `draft`/`released` sesuai rentang segmennya. Routing
master, operasi routing, dan jurnal buku besar tidak diubah. Run yang sudah `applied` tidak dapat
diterapkan ulang maupun dihapus (`422 finite_crp.run_already_applied`).

Tombol **Delete** memanggil `DELETE /api/finite-crp/{ulid}` dan hanya tersedia untuk run berstatus
`simulated`. Menghapus run ikut menghapus seluruh segmen operasi terjadwalnya.

## Tahapan & Status

| Status | Arti |
|---|---|
| `simulated` | Hasil simulasi; dapat dilihat, diterapkan, atau dihapus |
| `applied` | Sudah diterapkan ke tanggal rencana perintah produksi; final |

## Data Demo

Seeder modular `database/seeders/demo/finite-crp.php` dipanggil otomatis oleh `DatabaseSeeder` dan
bersifat idempoten. Seeder membuat dua run realistis pada perusahaan utama:

- `WCS-20260302-CRP001` — horizon `2026-03-02` s.d. `2026-03-06`, status `simulated`.
- `WCS-20260309-CRP002` — horizon `2026-03-09` s.d. `2026-03-13`, status `applied`.

Kedua run membaca pusat kerja, perintah produksi, dan operasi routing yang sudah ada. Bila data
induk manufaktur belum tersedia, seeder berhenti tanpa menulis baris apa pun.

## Pesan Kesalahan Umum

| Kode | HTTP | Penyebab dan tindakan |
|---|---|---|
| `finite_crp.zero_effective_capacity` | 422 | Kapasitas efektif pusat kerja nol (`efficiency_pct` atau `working_days_per_week` nol); perbaiki master pusat kerja |
| `finite_crp.horizon_exceeded` | 422 | Operasi tidak selesai dalam horizon atau horizon melebihi 366 hari; perpanjang horizon atau periksa beban |
| `finite_crp.run_already_applied` | 422 | Run sudah diterapkan; buat simulasi baru bila perlu penjadwalan ulang |
| `permission.denied` | 403 | Pengguna tidak memiliki izin `finite_crp`, `finite_crp.create`, `finite_crp.apply`, atau `finite_crp.delete` |
| `company.scope_forbidden` | 403 | Permintaan menyentuh perusahaan lain |

Rincian lengkap kode galat ada di `docs/api-error-codes.md`.

## Pertanyaan Umum (FAQ)

**Apakah simulasi mengubah tanggal perintah produksi?**
Tidak. Simulasi hanya menulis run dan segmen terjadwal. Perubahan tanggal rencana baru terjadi saat
tombol **Apply Schedule** dijalankan.

**Apakah penerapan jadwal membuat jurnal atau mutasi stok?**
Tidak. Penerapan hanya memperbarui `planned_start_date` dan `planned_end_date` perintah produksi;
tidak ada jurnal GL maupun mutasi stok.

**Mengapa utilisasi harian tidak pernah di atas 100%?**
Mesin finite loading membatasi alokasi setiap pusat kerja per hari sebesar kapasitas efektif harian
dan memecah operasi panjang menjadi segmen harian.

**Mengapa URL detail memakai ULID?**
Seluruh route API dan tautan halaman memakai ULID 26 karakter sebagai kunci publik, bukan ID numerik.

Panduan terkait: [Manufaktur Lanjutan](user-guide-advanced-manufacturing.md) dan
[Manufaktur, Perintah Produksi, dan Perencana MRP](user-guide-manufacturing-mrp.md).
