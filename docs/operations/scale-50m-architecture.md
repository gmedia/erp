# Arsitektur Skala 50 Juta Baris — General Ledger & Mutasi Stok

> **Status:** Runbook operasional kanonis Track `T9C` (`#1685` dan `#1694`).
> **Cakupan:** indeks covering, rollup saldo periodik multi-buku, cursor keyset 3-tuple, tuning MariaDB InnoDB, dan verifikasi `php artisan erp:scale-benchmark --json`.
> **Sifat perintah:** `erp:scale-benchmark` hanya-baca (*read-only*). Perintah ini tidak membangun ulang rollup, tidak mengubah baris jurnal, dan aman dijalankan pada data produksi sebelum upgrade.

Dokumen ini menjelaskan bagaimana ERP melayani buku besar (`journal_entries` + `journal_entry_lines`) dan mutasi stok (`stock_movements`) pada skala puluhan juta baris per perusahaan tanpa memindai ulang seluruh tabel pada setiap laporan atau paginasi. Semua contoh domain memakai placeholder netral (`perusahaan.contoh`).

## 1. Ringkasan Komponen

| Komponen | Lokasi | Peran |
|---|---|---|
| Migrasi indeks & kolom rollup | `database/migrations/2027_05_12_000400_add_gl_scale_covering_indexes_and_rollup_columns.php` | Menambah dua indeks covering `journal_entry_lines`, indeks cursor `stock_movements`, dan empat kolom rollup di `account_balances`. |
| Layanan rollup periodik | `app/Services/Accounting/GlPeriodicBalanceRollupService.php` | `rebuildPeriod()`, `readClosedRangeTotals()`, dan `invalidateForClosing()`. |
| Invalidasi pembukaan kembali | `app/Actions/PeriodClosings/ReopenPeriodAction.php` | Memanggil `invalidateForClosing()` di dalam transaksi yang sama saat periode dibuka kembali. |
| API cursor keyset | `app/Http/Controllers/Accounting/GlScaleCursorController.php` + `routes/api/gl-scale.php` | `GET /api/gl-scale/journal-lines` dan `GET /api/gl-scale/stock-movements`. |
| Scope buku & perusahaan | `app/Support/Accounting/BookQueryScope.php`, `app/Support/Company/CompanyQueryScope.php` | Menyelesaikan lapis buku (`STATUTORY`, extension, standalone) dan batas perusahaan pada query. |
| Verifikasi skala | `app/Console/Commands/RunScaleBenchmarkCommand.php` | `php artisan erp:scale-benchmark` untuk memeriksa indeks, paritas rollup `0.00`, dan anggaran memori streaming. |

## 2. Indeks Covering dan Rencana `EXPLAIN`

### 2.1 Daftar indeks

| Tabel | Nama indeks | Kolom (urut) | Fungsi utama |
|---|---|---|---|
| `journal_entry_lines` | `jel_entry_branch_acct_dc_cov_idx` | `(journal_entry_id, branch_id, account_id, debit, credit)` | Join dari `journal_entries` ke baris jurnal untuk agregasi trial balance/neraca/laba-rugi dan keyset cursor; `account_id`, `debit`, `credit` tercakup sehingga pembacaan tidak perlu kembali ke baris tabel. |
| `journal_entry_lines` | `jel_acct_entry_id_branch_dc_cov_idx` | `(account_id, journal_entry_id, id, branch_id, debit, credit)` | Detail GL terfilter akun (mis. buku besar per akun) dan verifikasi saldo per akun. |
| `stock_movements` | `sm_company_prod_date_id_cursor_idx` | `(company_id, product_id, moved_at, id)` | Paginasi keyset `(moved_at, id)` per perusahaan/produk tanpa `OFFSET` dan tanpa `Using temporary`. |

Migrasi bersifat aditif dan idempoten: indeks hanya dibuat bila belum ada, kolom rollup hanya ditambahkan bila belum ada. `down()` menghapus kolom lalu indeks dengan aman.

### 2.2 Query agregasi trial balance

Query representatif yang dijalankan `erp:scale-benchmark`:

```sql
SELECT journal_entry_lines.account_id,
       COALESCE(SUM(journal_entry_lines.debit), 0) AS debit_total,
       COALESCE(SUM(journal_entry_lines.credit), 0) AS credit_total
FROM journal_entry_lines
INNER JOIN journal_entries
        ON journal_entries.id = journal_entry_lines.journal_entry_id
WHERE journal_entries.fiscal_year_id = ?
  AND journal_entries.status = 'posted'
  AND journal_entries.entry_date >= ?
  AND journal_entries.entry_date <= ?
  AND journal_entries.company_id = ?
  AND journal_entries.book_code = ?
GROUP BY journal_entry_lines.account_id;
```

Pada MariaDB 11.x, rencana yang diharapkan untuk tabel `journal_entry_lines` memakai `jel_entry_branch_acct_dc_cov_idx` (kolom `key` pada `EXPLAIN`) dengan `Extra` mengandung `Using index`. Bila optimizer memilih indeks lain karena statistik tabel kecil, `possible_keys` tetap harus memuat salah satu indeks covering; perintah benchmark melaporkan keduanya (`key` dan `possible_keys`).

### 2.3 Query cursor keyset 3-tuple

Query streaming memakai urutan dan predikat yang sama dengan API `/api/gl-scale/journal-lines`:

```sql
SELECT journal_entry_lines.id AS line_id,
       journal_entry_lines.journal_entry_id AS entry_id,
       journal_entry_lines.account_id,
       journal_entry_lines.branch_id,
       journal_entry_lines.debit,
       journal_entry_lines.credit,
       journal_entries.entry_number,
       journal_entries.entry_date,
       journal_entries.status,
       journal_entries.book_code
FROM journal_entry_lines
INNER JOIN journal_entries
        ON journal_entries.id = journal_entry_lines.journal_entry_id
WHERE journal_entries.fiscal_year_id = ?
  AND journal_entries.status = 'posted'
  AND journal_entries.company_id = ?
  AND journal_entries.book_code = ?
  AND (
        journal_entries.entry_date > ?
     OR (journal_entries.entry_date = ? AND journal_entries.id > ?)
     OR (journal_entries.entry_date = ? AND journal_entries.id = ? AND journal_entry_lines.id > ?)
  )
ORDER BY journal_entries.entry_date, journal_entries.id, journal_entry_lines.id
LIMIT ?;
```

Kolom yang dipilih dari `journal_entry_lines` sengaja dibatasi pada kolom yang tercakup indeks covering (`id`, `journal_entry_id`, `account_id`, `branch_id`, `debit`, `credit`) agar MariaDB dapat memakai `jel_entry_branch_acct_dc_cov_idx` dengan `Using index`.

> **Catatan operasional:** setelah migrasi pada tabel besar, jalankan `ANALYZE TABLE journal_entry_lines, journal_entries, stock_movements, account_balances;` pada jam sepi agar optimizer memiliki statistik distribusi terbaru. Hindari `OPTIMIZE TABLE` tanpa jendela pemeliharaan karena dapat mengunci/menyalin tabel.

## 3. Rollup Saldo Periodik Multi-Buku

### 3.1 Kolom rollup

`account_balances` menyimpan total per lapis buku (`book_code`) dan per bulan (`period_year`, `period_month`):

- `regular_debit_total`, `regular_credit_total` — total jurnal reguler.
- `closing_debit_total`, `closing_credit_total` — total jurnal penutup tahunan (`journal_type = 'closing'`, `entry_number LIKE 'CL-%'`, atau `%-CL-%`).
- `debit_total` = `regular_debit_total + closing_debit_total`; `credit_total` = `regular_credit_total + closing_credit_total`.
- `last_recalculated_at` — cap waktu rollup terakhir dibangun/dibangun ulang.

Semua penjumlahan uang memakai BCMath skala 2 (`scale 2`), bukan float, sehingga paritas terhadap buku besar mentah wajib tepat `0.00`.

### 3.2 Aturan fast-path `readClosedRangeTotals()`

`GlPeriodicBalanceRollupService::readClosedRangeTotals($companyId, $fiscalYearId, $startDate, $endDate, $bookCode, $excludeClosingEntries, ...)` hanya mengembalikan rollup (bukan `null`) bila **semua** syarat berikut terpenuhi:

1. **Tanpa filter dimensi:** `branchId === null`, `departmentId === null`, dan `withoutDepartment === false`. Rollup bersifat level perusahaan; laporan per cabang/departemen selalu jatuh ke `journal_entry_lines`.
2. **Rentang bulan kalender penuh:** `startDate` adalah tanggal 1 dan `endDate` adalah hari terakhir bulan kalender, tidak terbalik, dan format `Y-m-d` valid.
3. **Lapis buku valid:** `BookQueryScope::resolveConstituentBooks($companyId, $bookCode)` berhasil. Buku `STATUTORY` hanya membaca lapis `STATUTORY`; buku `extension` (mis. `IFRS`) membaca lapis buku dasarnya (`STATUTORY`) **dan** lapis dirinya sendiri; buku `standalone` hanya membaca lapis dirinya sendiri. Konfigurasi extension tidak valid (mis. basis bukan leading book) membuat fast-path mengembalikan `null`.
4. **Semua bulan & semua lapis tertutup:** untuk setiap lapis buku dan setiap bulan dalam rentang, ada `PeriodClosing` dengan `status = 'closed'`, `book_code` lapis tersebut, `fiscal_year_id` target, dan `closed_at` tidak null.
5. **Rollup ada dan segar:** baris `account_balances` untuk perusahaan, tahun fiskal, lapis buku, tahun/bulan tersebut tidak kosong dan setiap baris memiliki `last_recalculated_at >= closed_at` periode penutupan terakhir.

Bila salah satu syarat gagal, method mengembalikan `null` dan pemanggil wajib fallback ke `journal_entry_lines` mentah. Rollup tidak pernah mengembalikan angka parsial.

### 3.3 Multi-buku per lapis

- Buku `leading` (termasuk `STATUTORY`) adalah sumber dasar.
- Buku `extension` (mis. `IFRS`) menyajikan total gabungan lapis buku dasar + delta lapis extension. Karena itu `readClosedRangeTotals()` menjumlahkan rollup tiap lapis yang tertutup; bila lapis dasar belum tertutup atau rollup-nya basi, seluruh pembacaan extension fallback ke buku besar mentah.
- Buku `standalone` tidak mewarisi lapis buku lain.

### 3.4 Invalidasi transaksional saat periode dibuka kembali

`ReopenPeriodAction::execute()` membalik jurnal penutup (bila ada), mengubah status `PeriodClosing` menjadi `reopened`, lalu memanggil `GlPeriodicBalanceRollupService::invalidateForClosing()` **di dalam transaksi database yang sama**:

- Penutupan buku **leading** (termasuk `STATUTORY`) menginvalidasi seluruh lapis buku pada periode tersebut (`last_recalculated_at = null`) karena buku extension bergantung pada buku dasar.
- Penutupan buku **non-leading** hanya menginvalidasi lapis buku itu sendiri.
- Penutupan **tahunan** (`period_month = null`) menginvalidasi seluruh tahun fiskal untuk cakupan buku tersebut.
- Setelah invalidasi, `readClosedRangeTotals()` mengembalikan `null` (karena `last_recalculated_at` null atau lebih lama dari `closed_at`) sampai rollup dibangun ulang dengan `rebuildPeriod()`.

## 4. API Cursor Keyset

### 4.1 `GET /api/gl-scale/journal-lines`

- **Izin:** `general_ledger_report` atau `journal_entry`.
- **Filter:** `book_code`, `account_id`, `branch_id`, `start_date`, `end_date`.
- **Cursor 3-tuple:** `cursor_date`, `cursor_entry_id`, `cursor_line_id` — ketiganya wajib dikirim bersamaan atau tidak sama sekali (selain itu `422`).
- **Urutan deterministik:** `(journal_entries.entry_date, journal_entries.id, journal_entry_lines.id)`.
- **Predikat halaman berikutnya:**

  ```sql
  (entry_date > :cursor_date)
  OR (entry_date = :cursor_date AND journal_entries.id > :cursor_entry_id)
  OR (entry_date = :cursor_date AND journal_entries.id = :cursor_entry_id
      AND journal_entry_lines.id > :cursor_line_id)
  ```

- **Halaman:** `per_page` dibatasi `1..500` (default `100`). Respons memuat `data` dan `meta` (`per_page`, `has_more`, `next_cursor` berisi tiga kunci cursor atau `null`).
- **Scope:** `CompanyQueryScope::applyColumn()` pada `journal_entries.company_id` dan `BookQueryScope::apply()` pada `journal_entries.book_code`; hanya jurnal `status = 'posted'`.

### 4.2 `GET /api/gl-scale/stock-movements`

- **Izin:** `stock_movement` (scope cabang/gudang tetap divalidasi terhadap perusahaan aktif).
- **Filter:** `product_id`, `warehouse_id`, `start_date`, `end_date`.
- **Cursor 2-tuple:** `cursor_date` (atau `cursor_moved_at`) dan `cursor_id` — wajib berpasangan.
- **Urutan deterministik:** `(stock_movements.moved_at, stock_movements.id)`, dilayani `sm_company_prod_date_id_cursor_idx`.
- **Scope:** `CompanyQueryScope::applyColumn()` pada `stock_movements.company_id`.

### 4.3 Mengapa tanpa `OFFSET`

`OFFSET` besar memaksa MariaDB memindai dan membuang N baris setiap halaman sehingga biaya membengkak linear terhadap kedalaman halaman. Cursor tuple memungkinkan pencarian langsung ke posisi terakhir melalui indeks, stabil terhadap penyisipan baris baru di antara halaman, dan tidak menyimpan state di server (aman untuk Octane multi-node). Klien wajib meneruskan `next_cursor` apa adanya dan berhenti saat `has_more = false`.

## 5. Tuning MariaDB InnoDB

Rekomendasi berikut adalah titik awal untuk server database khusus (bukan container aplikasi) dengan RAM memadai. Sesuaikan dengan beban dan ukur ulang setelah perubahan.

### 5.1 Buffer pool dan I/O

- **`innodb_buffer_pool_size`**: 50–70% RAM fisik server database. Contoh untuk server 32 GB: `20G`–`24G`; untuk 64 GB: `40G`–`48G`. Pastikan working set indeks `journal_entry_lines`, `journal_entries`, `stock_movements`, dan `account_balances` sebagian besar muat di buffer pool.
- **`innodb_buffer_pool_instances`**: `4`–`8` (satu instance per ~1–2 GB buffer pool) untuk mengurangi kontensi latch.
- **`innodb_io_capacity`** dan **`innodb_io_capacity_max`**: `2000`/`4000` untuk SSD NVMe (mulai `200`/`2000` untuk disk putar).
- **`innodb_flush_log_at_trx_commit = 1`** untuk durabilitas transaksi finansial; jangan turunkan ke `2`/`0` pada ledger produksi.
- **`innodb_redo_log_capacity`** (MariaDB 11.x): `4G`–`8G` atau lebih untuk beban tulis batch/penutupan periode yang intensif.

### 5.2 Query & sorting

- **`join_buffer_size`**: `4M`–`16M` per koneksi; jangan berlebihan karena bersifat per-session.
- **`tmp_table_size`** dan **`max_heap_table_size`**: samakan, mis. `64M`–`256M`, untuk `GROUP BY` trial balance yang masih memakai tabel sementara di memori.
- **`sort_buffer_size`**: `2M`–`8M` per session; keyset cursor seharusnya tidak memerlukan sort besar.
- **`innodb_stats_persistent = 1`** (default) dan perbarui statistik dengan `ANALYZE TABLE` setelah migrasi/backfill besar.
- Pantau rasio hit buffer pool:

  ```sql
  SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_reads';
  SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_read_requests';
  ```

  Rasio `reads / read_requests` sebaiknya tetap sangat kecil (di bawah 1%) pada beban normal. Jika terus naik, perbesar buffer pool atau tambahkan RAM.

### 5.3 Contoh potongan konfigurasi

```ini
[mysqld]
innodb_buffer_pool_size = 24G
innodb_buffer_pool_instances = 8
innodb_io_capacity = 2000
innodb_io_capacity_max = 4000
innodb_flush_log_at_trx_commit = 1
innodb_redo_log_capacity = 8G
join_buffer_size = 8M
tmp_table_size = 128M
max_heap_table_size = 128M
sort_buffer_size = 4M
innodb_stats_persistent = 1
```

> **Peringatan:** nilai di atas contoh untuk server database 32 GB. Jangan menyalin mentah ke host dengan RAM lebih kecil; `innodb_buffer_pool_size` yang melebihi RAM dapat memicu OOM killer.

## 6. Menjalankan `erp:scale-benchmark`

### 6.1 Perintah dasar

```bash
php artisan erp:scale-benchmark --json
```

Opsi yang tersedia:

| Opsi | Default | Keterangan |
|---|---|---|
| `--company-id=` | perusahaan default | ID perusahaan target. |
| `--fiscal-year-id=` | tahun fiskal yang mencakup hari ini, atau tahun fiskal terbaru | ID tahun fiskal target. |
| `--book-code=` | `STATUTORY` | Kode buku target (mis. `STATUTORY`, `IFRS`). |
| `--batch-size=` | `500` | Ukuran halaman keyset cursor. |
| `--max-batches=` | `20` | Jumlah maksimum halaman yang dialirkan. |
| `--memory-cap-mb=` | `64` | Ambang maksimum delta memori streaming (MB). |
| `--json` | nonaktif | Keluaran JSON terstruktur; tanpa ini perintah mencetak tabel ringkas. |

### 6.2 Tiga invarian yang diverifikasi

1. **`indexes_ok`** — ketiga indeks (`jel_entry_branch_acct_dc_cov_idx`, `jel_acct_entry_id_branch_dc_cov_idx`, `sm_company_prod_date_id_cursor_idx`) ada, dan `EXPLAIN` untuk query agregasi TB serta query cursor keyset 3-tuple menunjukkan indeks covering tersedia (`key` dan/atau `possible_keys`).
2. **`parity_ok` / `max_drift`** — untuk setiap periode tertutup (`PeriodClosing.status = 'closed'`) pada perusahaan/tahun fiskal/buku target yang rollup-nya tersedia dan segar, total `(debit_total, credit_total)` rollup dibandingkan dengan agregasi mentah `journal_entry_lines` (memakai `BookQueryScope::apply` dan `CompanyQueryScope::applyColumn`) dalam BCMath skala 2. Drift wajib `0.00`. Bila belum ada periode tertutup yang rollup-nya tersedia, laporan berisi `checked_periods = 0`, `max_drift = "0.00"`, `status = "ok"`.
3. **`memory_ok` / `peak_delta_mb`** — baseline `memory_get_usage(true)` diukur, lalu hingga `max-batches` halaman `batch-size` baris dialirkan dengan cursor 3-tuple tanpa menahan halaman sebelumnya (`gc_collect_cycles()`). `peak_delta_mb` wajib `<= --memory-cap-mb` (default `64`). Nilai `--memory-cap-mb=0` atau negatif selalu gagal karena anggaran nol tidak dapat dipenuhi.

Exit code `0` (`SUCCESS`) hanya dikembalikan bila ketiga invarian terpenuhi; kegagalan apa pun mengembalikan `1` (`FAILURE`). Perintah tidak pernah menulis ke database.

### 6.3 Contoh keluaran JSON

```json
{
    "company_id": 1,
    "fiscal_year_id": 1,
    "book_code": "STATUTORY",
    "batch_size": 500,
    "max_batches": 20,
    "memory_cap_mb": 64,
    "indexes_ok": true,
    "explain": {
        "indexes": {
            "jel_entry_branch_acct_dc_cov_idx": true,
            "jel_acct_entry_id_branch_dc_cov_idx": true,
            "sm_company_prod_date_id_cursor_idx": true
        },
        "tb_aggregation": {
            "key": "jel_entry_branch_acct_dc_cov_idx",
            "possible_keys": "journal_entry_lines_journal_entry_id_index,jel_entry_branch_acct_dc_cov_idx",
            "type": "ref",
            "index_available": true
        },
        "keyset_cursor": {
            "key": "jel_entry_branch_acct_dc_cov_idx",
            "possible_keys": "journal_entry_lines_journal_entry_id_index,jel_entry_branch_acct_dc_cov_idx",
            "type": "ref",
            "index_available": true
        }
    },
    "parity_ok": true,
    "max_drift": "0.00",
    "drift": "0.00",
    "checked_periods": 12,
    "memory_ok": true,
    "peak_delta_mb": 1.5,
    "peak_delta_bytes": 1572864,
    "streamed_rows": 10000,
    "batches": 20,
    "status": "ok"
}
```

### 6.4 CI dan pemeriksaan pra-upgrade

- **CI / Pest:** `tests/Feature/Scale/GlScaleBenchmarkCommandTest.php` menjalankan `erp:scale-benchmark --json` pada skema hasil migrasi dengan periode multi-buku tertutup, memverifikasi `indexes_ok`, `parity_ok`, `max_drift = "0.00"`, `memory_ok`, `peak_delta_mb < 64`, serta mendeteksi drift rollup yang disengaja dan pelanggaran `--memory-cap-mb`.
- **Pra-upgrade produksi (read-only):**
  1. Siapkan cadangan database dan catat baseline metrik.
  2. Jalankan migrasi aditif (`php artisan migrate --force`).
  3. Jalankan `php artisan erp:scale-benchmark --json --company-id=<id> --fiscal-year-id=<id> --book-code=STATUTORY` dan ulangi untuk buku extension (mis. `--book-code=IFRS`).
  4. Periksa `indexes_ok = true`, `parity_ok = true`, `max_drift = "0.00"`, dan `memory_ok = true`. Bila `checked_periods = 0`, artinya belum ada rollup periode tertutup yang segar; jalankan `rebuildPeriod()` untuk periode tertutup bila ingin mengaktifkan fast-path, lalu ulangi benchmark.
  5. Untuk beban puncak, jalankan dengan `--batch-size=500 --max-batches=20` (default) dan pantau `peak_delta_mb`; naikkan `--max-batches` hanya pada lingkungan uji untuk mengukur streaming lebih panjang.
- **Jangan** menjalankan perintah benchmark bersamaan dengan proses `rebuildPeriod()` atau penutupan periode pada perusahaan yang sama bila sedang mengukur paritas; tunggu transaksi selesai agar snapshot rollup konsisten.

## 7. Checklist Operasional Singkat

- [ ] Migrasi `2027_05_12_000400` sudah berjalan dan ketiga indeks ada.
- [ ] `ANALYZE TABLE` dijalankan setelah migrasi/backfill besar.
- [ ] `innodb_buffer_pool_size` disesuaikan dengan RAM host database.
- [ ] `php artisan erp:scale-benchmark --json` mengembalikan `status: "ok"` dan exit code `0`.
- [ ] `peak_delta_mb < 64` pada beban streaming default; tidak ada retensi halaman sebelumnya.
- [ ] `ReopenPeriodAction` menginvalidasi rollup secara transaksional sebelum periode ditutup ulang dan rollup dibangun ulang.
