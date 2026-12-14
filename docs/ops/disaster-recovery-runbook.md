# Runbook Disaster Recovery & Catatan Drill (T5D-PR6, #1375)

> **Status:** Operasional. Prosedur pemulihan rinci tetap dirujuk ke runbook kanonis [disaster-recovery-runbook.md](../operations/disaster-recovery-runbook.md) (`docs/operations/`); dokumen ini menambahkan sasaran RPO/RTO, skenario, prasyarat, strategi cadangan, **catatan drill yang benar-benar dijalankan**, dan checklist pasca-insiden.
> **Terkait:** [high-availability-blueprint.md](../operations/high-availability-blueprint.md) · [iso-27001-control-mapping.md](../operations/iso-27001-control-mapping.md) · [user-guide-backup.md](../user-guide-backup.md) · [minio-bucket-isolation.md](../operations/minio-bucket-isolation.md)

Dokumen ini ditulis untuk operator on-premise mid-market. Tidak ada nama perusahaan, domain, IP, atau kredensial di dalamnya. Nilai dalam `<...>` adalah placeholder yang diisi operator.

**Penanda status yang dipakai di seluruh dokumen:**
- **[DIJALANKAN]** — benar-benar dieksekusi pada drill 2026-12-13 di lingkungan sekali-pakai, dengan hasil tercatat di §5.
- **[DIVALIDASI]** — perintah diverifikasi keberadaannya (`--help`, `php artisan list`) atau dry-run, tetapi tidak mengubah data.
- **[RENCANA]** — belum dieksekusi; wajib dijalankan operator pada host pemulihan atau drill berikutnya.

---

## 1. Lingkup dan sasaran

### 1.1 Asumsi

- Instalasi on-premise satu perusahaan atau beberapa perusahaan (multi-tenant per cabang) dalam satu database.
- Database MariaDB dan object storage (S3/MinIO) dikelola operator; topologi HA multi-node mengikuti [high-availability-blueprint.md](../operations/high-availability-blueprint.md).
- Volume transaksi mid-market: ratusan sampai ribuan jurnal per hari. Angka di bawah adalah **usulan awal** yang harus disetujui pemilik bisnis, bukan komitmen yang sudah diuji pada beban produksi.

### 1.2 Sasaran RPO / RTO (usulan default)

| Komponen | RPO (maks. kehilangan data) | RTO (maks. waktu pulih) | Dasar |
|---|---|---|---|
| Database keuangan (jurnal, buku besar, pajak, transaksi) | **24 jam** dengan `backup:run` harian; **≤ 1 jam** bila ditambah binlog/snapshot | **4 jam** | Sesuai tier 1 di [runbook kanonis §1](../operations/disaster-recovery-runbook.md) |
| Objek privat (lampiran, ekspor, bukti bayar, berkas Coretax) | 24 jam (replikasi bucket) | 8 jam | Tier 2 |
| Aset branding publik | 24 jam | 8 jam | Tier 3; dapat dibuat ulang |
| Cache, antrean, riwayat kesehatan | tidak kritis | 2 jam | Tier 4; job diulang dari sumber |

> **Catatan:** RPO 24 jam hanya berlaku jika operator tidak menambah snapshot/binlog. `backup:run` bawaan menghasilkan dump harian pukul 01:30 (lihat §3.1), sehingga kehilangan data maksimum bisa mendekati 24 jam. Pemilik bisnis wajib memutuskan apakah angka ini diterima.

### 1.3 Skenario yang dicakup

| # | Skenario | Dampak | Prosedur utama |
|---|---|---|---|
| S1 | Kehilangan atau korupsi database | Data transaksi hilang/tidak konsisten | Restore DB dari arsip terverifikasi (§4 langkah 4) |
| S2 | Kehilangan node aplikasi | Layanan tidak tersedia | Nyalakan node baru dari image + `.env` dari vault; LB mengalihkan trafik |
| S3 | Kehilangan object storage | Lampiran dan ekspor hilang | Mirror dari replika bucket (§4 langkah 5) |
| S4 | Penghapusan tidak sengaja (data atau berkas) | Data bisnis hilang sebagian | Restore parsial ke **lingkungan terpisah** lalu ekspor baris yang hilang; jangan menimpa produksi |
| S5 | Ransomware / enkripsi massal | Database, berkas, dan cadangan lokal terenkripsi | Isolasi host, gunakan arsip **offsite yang tidak terhubung**, verifikasi checksum sebelum dipakai (§4 langkah 1 & 2) |

---

## 2. Prasyarat

### 2.1 Tujuan cadangan

- **Disk `backups`** (Laravel): bila `FILESYSTEM_DISK=s3`, memakai bucket privat yang sama dengan disk `s3` dengan `visibility=private`; selain itu lokal di `storage/app/backups` atau `BACKUP_LOCAL_ROOT`.
- **Offsite wajib**: salinan arsip harus berada di luar server aplikasi (bucket privat terpisah atau media offline). Arsip hanya di host yang sama **tidak** memenuhi S5.
- Bucket publik (`public_assets`) dan bucket privat **tidak boleh** berbagi nama; uji ini ada di `DisasterRecoveryReadinessTest`.

### 2.2 Kunci dan rahasia

| Item | Lokasi | Aturan |
|---|---|---|
| `APP_KEY` | Vault rahasia | Harus identik dengan sumber. Berbeda = data terenkripsi (mis. `two_factor_secret`) tidak terbaca |
| `.env` / `.env.production` | Vault rahasia | Jangan di repo atau tiket |
| `BACKUP_ARCHIVE_PASSWORD` | Pengelola kata sandi tim IT Ops | Wajib disetel di produksi (AES-256). Tanpa kata sandi, arsip tidak bisa dibuka |
| Kredensial object storage | Vault | Akses bucket privat dengan kredensial terpisah dari aplikasi bila memungkinkan |

### 2.3 Peran dan eskalasi (berbasis peran, bukan orang)

| Peran | Tanggung jawab |
|---|---|
| **Operator DR** | Menjalankan prosedur, mencatat waktu dan hasil |
| **Reviewer data** | Memverifikasi ledger dan sampel dokumen (§4 langkah 6) |
| **Pemilik bisnis (finance)** | Menyetujui RPO aktual dan keputusan switch trafik |
| **Admin keamanan / IT Ops** | Akses vault, kata sandi arsip, dan audit forensik |
| **Eskalasi** | Pemilik bisnis → penanggung jawab infrastruktur; **nomor kontak dicatat di tiket internal, bukan di dokumen ini** |

### 2.4 Monitoring dan alert

- `GET /api/system-health` dan `php artisan system-health:run` (scheduler tiap 5 menit) memeriksa database, Valkey, object storage, backup terakhir, migrasi, queue, dan scheduler.
- Backup dianggap tidak sehat bila arsip terakhir lebih tua dari **1 hari** (`MaximumAgeInDays => 1`) atau total melebihi **5000 MB** (`config/backup.php` → `monitor_backups`).
- Notifikasi kegagalan masuk ke in-app dan email admin dari Pengaturan (kanal Spatie dikosongkan di `config/backup.php`).

---

## 3. Strategi cadangan

### 3.1 Yang dicadangkan dan jadwal

| Komponen | Dicadangkan oleh | Jadwal | Catatan |
|---|---|---|---|
| Database MariaDB | `php artisan backup:run` (dump gzip, `--single-transaction --routines --triggers`) | Harian 01:30 (`routes/console.php`) | `source.files.include` **kosong**: berkas object storage **tidak** masuk ZIP |
| Retensi arsip | `php artisan backup:clean` | Harian 02:30 | Default: semua 7 hari, harian 16 hari, mingguan 8, bulanan 4, tahunan 2; maks. 5000 MB |
| Bucket privat | Replika/versioning di luar aplikasi (`mc mirror`, snapshot storage) | **[RENCANA]** operator | Wajib; aplikasi tidak melakukannya |
| Bucket publik | Replika di luar aplikasi | **[RENCANA]** operator | Dapat dibuat ulang dari aset branding |
| `.env`, `APP_KEY`, kata sandi arsip | Vault rahasia | Saat ada perubahan | Di luar arsip aplikasi, sengaja |
| Konfigurasi host/compose | Repo (versi tag) + catatan versi | Saat rilis | Pastikan versi repo sama dengan versi saat cadangan dibuat |

### 3.2 Retensi (selaras dengan kebijakan ISO)

- **Arsip cadangan** mengikuti default `config/backup.php` atau nilai admin di Pengaturan (lihat [user-guide-backup.md](../user-guide-backup.md)).
- **Dokumen fiskal/pajak** (jurnal, faktur, Coretax, POS terposting) wajib tersedia **10 tahun** (UU KUP). Retensi cadangan 2 tahun bawaan **tidak** cukup untuk memenuhi ini. Operator wajib memastikan data 10 tahun ada di **arsip jangka panjang terpisah** (mis. snapshot tahunan yang tidak dipangkas), sesuai [iso-27001-control-mapping.md §3](../operations/iso-27001-control-mapping.md).
- Arsip yang dibuat dari rentang yang dipangkas `backup:clean` tidak dapat dipulihkan; pastikan arsip jangka panjang sudah disalin sebelum pemangkasan.

### 3.3 Verifikasi arsip

| Pemeriksaan | Perintah | Status |
|---|---|---|
| Daftar arsip dan kesehatan disk | `php artisan backup:list` | **[DIVALIDASI]** (perintah ada; keluarannya di §5) |
| Pemantauan kesehatan | `php artisan backup:monitor` | **[DIVALIDASI]** |
| Pembersihan retensi (dry-run tidak tersedia) | `php artisan backup:clean` | **[DIVALIDASI]** `--help` saja; **jangan** dijalankan di drill |
| Checksum arsip | `sha256sum -c arsip.zip.sha256` | **[DIJALANKAN]** pada dump drill |
| Integritas gzip | `gzip -t db-dumps/*.sql.gz` | **[DIJALANKAN]** |
| Arsip terenkripsi | `7z t -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip` | **[RENCANA]** (drill memakai dump langsung, tanpa ZIP terenkripsi) |

> **Perhatian:** tidak ada perintah pemeriksaan arsip bernama "check" maupun perintah pemulihan otomatis di aplikasi ini. Gunakan `backup:monitor` dan `backup:list`; pemulihan dilakukan manual dengan `mariadb`/`7z`/`mc` sesuai runbook kanonis.

### 3.4 Frekuensi drill pemulihan

- **Drill tabletop** (verifikasi perintah dan checklist): setiap **3 bulan**.
- **Drill restore penuh** ke host bersih (DB + bucket + verifikasi ledger): setiap **6 bulan**, dan setelah perubahan skema besar atau perubahan `APP_KEY`/kata sandi arsip.
- Setiap drill menghasilkan catatan di §5 (salin tabel, isi tanggal dan hasil).

---

## 4. Prosedur pemulihan (langkah demi langkah)

Urutan ini mengikuti [runbook kanonis §3](../operations/disaster-recovery-runbook.md). Pada tiap langkah, **hentikan dan rollback** jika kriteria di §4.1 terpenuhi.

### 4.0 Persiapan host pemulihan

1. Siapkan host bersih dengan Docker dan repo pada **tag rilis yang sama** dengan cadangan.
2. Pastikan host **tidak** terhubung ke jaringan yang sama dengan produksi bila kejadian S5 (ransomware) dicurigai.
3. Catat waktu mulai (untuk RTO).

### 4.1 Kriteria abort / rollback

Hentikan dan pertahankan host lama bila salah satu terjadi:

- Checksum arsip tidak cocok (`sha256sum -c` gagal). **Jangan** pakai arsip itu.
- `gzip -t` atau `7z t` gagal.
- Restore DB menghasilkan error (exit code ≠ 0).
- Invarian ledger tidak seimbang (§4.6).
- Versi repo pemulihan tidak sama dengan versi cadangan dan tidak ada rencana migrasi yang disetujui.

Rollback: hapus database/bucket sementara, pertahankan produksi, dan ulangi dari arsip terverifikasi sebelumnya.

### 4.2 Verifikasi arsip sebelum restore

```bash
sha256sum -c arsip.zip.sha256
7z t -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip                     # arsip produksi terenkripsi
7z x -p"$BACKUP_ARCHIVE_PASSWORD" arsip.zip 'db-dumps/*.sql.gz' -so | gzip -t
```

### 4.3 Nyalakan hanya data tier

Pastikan MariaDB, Valkey, dan MinIO/S3 hidup dan dapat dijangkau. **Jangan** nyalakan `app`, `queue`, `assistant-queue`, atau `scheduler` sebelum data dipulihkan.

### 4.4 Restore database

```bash
gunzip -c db-dumps/database.sql.gz | mariadb -h <host-db> -u <user-db> -p <database-pemulihan>
```

Gunakan database **baru** (`<database-pemulihan>`) lebih dulu; baru setelah lulus verifikasi ditukar sesuai rencana cutover.

### 4.5 Restore objek

```bash
mc alias set erp "$S3_ENDPOINT" "$AWS_ACCESS_KEY_ID" "$AWS_SECRET_ACCESS_KEY"
mc mirror --overwrite /backup/<bucket-privat> erp/<bucket-privat>
mc mirror --overwrite /backup/<bucket-publik>  erp/<bucket-publik>
mc anonymous get erp/<bucket-privat>    # harus "none"
```

### 4.6 Migrasi, cache, dan verifikasi

```bash
php artisan migrate:status                 # semua "Ran" jika versi sama; tidak ada migrasi baru yang diharapkan
php artisan optimize:clear
php artisan system-health:run
```

Verifikasi wajib sebelum trafik dialihkan:

1. **Kesehatan**: `database`, `redis`, `object_storage` berstatus `ok`.
2. **Login**: akun uji berhasil login; kanal yang menegakkan 2FA memverifikasi kode.
3. **Trial balance** (SQL di bawah): selisih debit dan kredit harus 0.
4. **Jumlah dokumen inti**: dibandingkan dengan catatan sumber (users, branches, assets, journal_entries, approval_requests, journal_entry_lines).
5. **Smoke test modul**: buka satu laporan keuangan, satu dokumen pajak/Coretax, satu dokumen gudang (WMS), satu order manufaktur, dan satu fitur portal. Modul yang tidak dipakai instalasi dicatat sebagai "tidak diuji".
6. **Unduh lampiran privat**: akses anonim tanpa tanda tangan ditolak.

```sql
SELECT COALESCE(SUM(jel.debit), 0)  AS total_debit,
       COALESCE(SUM(jel.credit), 0) AS total_credit
FROM journal_entry_lines jel
INNER JOIN journal_entries je ON je.id = jel.journal_entry_id
WHERE je.status = 'posted';
```

Lulus bila `bccomp(total_debit, total_credit, 2) === 0`.

### 4.7 Switch trafik dan nyalakan layanan

```bash
docker compose -f docker-compose.dist.yml up -d app queue assistant-queue scheduler
```

`scheduler` **harus tepat satu replika** agar tugas terjadwal tidak berjalan ganda. Setelah cutover, pantau `system-health` minimal **24 jam**.

---

## 5. Catatan drill

### 5.1 Drill restore nyata — 2026-12-13 (dijalankan di worker, lingkungan sekali-pakai)

**Lingkup dan batas:** dump dibuat dari database **dev** `laravel` (MariaDB 11.4 di kontainer Sail) dengan **baca-saja**; restore dilakukan ke kontainer MariaDB **baru sekali-pakai** tanpa port terpublikasi dan tanpa volume data dev, lalu kontainer dihapus. Database produksi/demo **tidak disentuh**. Bucket MinIO dan migrasi **tidak** diuji pada drill ini.

| Item | Hasil |
|---|---|
| Tanggal | 2026-12-13 (UTC lingkungan worker) |
| Lingkungan | Worker dev (Docker), MariaDB `11.4` sumber (dev) → MariaDB `11.4` sekali-pakai |
| Operator | Agent otomatis (sesi OpenCode), tanpa operator manusia |
| Arsip | `dump-laravel.sql.gz` (ukuran 350.648 byte) |
| Checksum SHA-256 | `e71da46aee2e79a8b5f09f2ddcab25deb5434741285ee60d64815f6b2deb2b97` |
| Verifikasi arsip | `sha256sum -c` OK; `gzip -t` OK |
| Waktu restore DB | 5 detik (dari gzip ke MariaDB) |
| Dump flags | `--single-transaction --routines --triggers --default-character-set=utf8mb4` |

**Perbandingan data sumber vs hasil restore** (query yang sama persis):

| Metrik | Sumber (dev) | Hasil restore | Sama? |
|---|---|---|---|
| Jurnal posted (baris `journal_entries` status `posted`) | 422 | 422 | ✅ |
| Total debit posted | 11.867.405.602,00 | 11.867.405.602,00 | ✅ |
| Total kredit posted | 11.867.405.602,00 | 11.867.405.602,00 | ✅ |
| Selisih debit − kredit | 0,00 | 0,00 | ✅ (seimbang) |
| `users` | 9 | 9 | ✅ |
| `branches` | 5 | 5 | ✅ |
| `assets` | 15 | 15 | ✅ |
| `journal_entries` (semua status) | 423 | 423 | ✅ |
| `approval_requests` | 64 | 64 | ✅ |
| `journal_entry_lines` | 880 | 880 | ✅ |
| Jumlah tabel di skema | — | 239 | (tidak dibandingkan terhadap sumber) |

**Hasil:** restore DB lulus verifikasi ledger dan hitungan baris pada lingkup yang diuji. Kontainer drill dihapus setelah verifikasi.

**Yang tidak dieksekusi pada drill ini:**
- Restore bucket MinIO/S3 (tidak dilakukan; lampiran tidak diuji).
- `backup:run` pada disk `backups` dan pengujian arsip ZIP terenkripsi `BACKUP_ARCHIVE_PASSWORD` (tidak dijalankan; dump dibuat langsung dengan `mariadb-dump`).
- `migrate`, `optimize:clear`, startup `app`/`queue`/`scheduler`, login, smoke test modul, dan switch trafik (tidak dilakukan; hanya data tier).
- Pengukuran RTO end-to-end (hanya durasi restore DB).

**Temuan:**
1. **`backup:monitor` merah di lingkungan dev** — disk `backups` kosong (`No backups present`; `Maximumageindays` gagal). Ini **benar**: `backup:run` belum pernah dijalankan di dev. Pada produksi, arsip harus ada sebelum drill.
2. **Perintah pemeriksaan arsip "check" tidak tersedia.** Perintah yang benar adalah `backup:monitor`/`backup:list`.
3. **Perintah restore otomatis tidak tersedia.** Pemulihan selalu manual (`mariadb`/`7z`/`mc`).
4. **Dump langsung bukan arsip aplikasi.** Drill ini memverifikasi kemampuan pulih dari dump, **bukan** dari arsip `backup:run` (ZIP). Drill penuh berikutnya wajib memakai arsip ZIP hasil `backup:run`.
5. Perintah `mariadb` di dalam kontainer memerlukan kata sandi root; drill memasukkannya lewat variabel lingkungan kontainer (nilai tidak dicatat).

### 5.2 Validasi perintah (tabletop) — dijalankan

| Perintah | Hasil validasi |
|---|---|
| `php artisan backup:run --help` | ✅ Ada; opsi `--only-db`, `--only-to-disk`, `--db-name`, `--timeout`, `--tries` tersedia |
| `php artisan backup:list` | ✅ Dijalankan; melaporkan disk `backups` tidak berisi arsip |
| `php artisan backup:monitor` | ✅ Dijalankan; hasil "unhealthy" (lihat temuan 1) |
| `php artisan backup:clean --help` | ✅ Ada; **tidak** dijalankan (akan menghapus arsip) |
| Perintah "check" untuk arsip (nama `backup:` + check) | ❌ Tidak ada (`php artisan list backup`) |
| Perintah restore otomatis (nama `backup:` + restore) | ❌ Tidak ada (`php artisan list backup`) |
| `mc`, `7z` di host worker | ❌ Tidak terpasang; langkah ini **[RENCANA]** untuk operator |

### 5.3 Kewajiban operator (follow-up)

- [ ] **[RENCANA]** Jalankan `php artisan backup:run` pada lingkungan staging/produksi dan pastikan arsip ZIP `> 0` byte di disk `backups` (offsite).
- [ ] **[RENCANA]** Drill restore penuh dari **arsip ZIP** `backup:run` (dengan `BACKUP_ARCHIVE_PASSWORD`) ke host bersih, termasuk bucket, migrasi (`migrate:status`), login, dan smoke test.
- [ ] **[RENCANA]** Ukur RTO end-to-end dan isi tabel §5.1 untuk drill itu.
- [ ] **[RENCANA]** Tetapkan RPO resmi (§1.2) dan jadwal snapshot tambahan bila 24 jam tidak diterima.
- [ ] **[RENCANA]** Pasang replika bucket privat (`mc mirror` atau versioning) — aplikasi tidak melakukannya.
- [ ] **[RENCANA]** Pastikan arsip jangka panjang untuk retensi fiskal 10 tahun (§3.2).

---

## 6. Checklist pasca-insiden

### 6.1 Segera setelah pemulihan

- [ ] Catat waktu deteksi, waktu mulai pemulihan, dan waktu trafik kembali (RTO aktual).
- [ ] Catat arsip yang dipakai, checksum-nya, dan selisih waktu data terakhir vs insiden (RPO aktual).
- [ ] Ambil snapshot kondisi sebelum perbaikan (log, status kontainer, konfigurasi) **sebelum** menghapus sesuatu.
- [ ] Bekukan perubahan data sampai verifikasi ledger (§4.6) lulus.

### 6.2 Verifikasi integritas data

- [ ] Trial balance seimbang dan dibandingkan dengan periode terakhir yang diketahui benar.
- [ ] Jumlah dokumen inti dibandingkan dengan catatan sebelum insiden.
- [ ] Transaksi yang terjadi di antara waktu cadangan dan insiden diidentifikasi dan diinput ulang dari dokumen sumber (bukan ditebak).
- [ ] Log audit (`activity_log`) dan log keamanan (`security_logs`) dari rentang tersebut diperiksa.

### 6.3 Komunikasi

- [ ] Pemilik bisnis menerima ringkasan: apa yang hilang, rentang waktu, dan langkah yang sudah diambil.
- [ ] Pengguna terdampak diberi tahu bila ada transaksi yang harus diinput ulang.
- [ ] Jika ada data pribadi yang terdampak, tinjau kewajiban pemberitahuan sesuai UU PDP bersama penasihat hukum (di luar lingkup repo).

### 6.4 Forensik dan retensi bukti

- [ ] Simpan log aplikasi (`storage/logs/`), log kontainer, dan log sistem host dalam arsip terpisah yang tidak diubah.
- [ ] Simpan arsip yang rusak atau dicurigai (jangan dihapus) untuk analisis.
- [ ] Catat akun dan kredensial yang mungkin tersusupkan; rotasi `APP_KEY` **tidak** dilakukan tanpa rencana (akan memutus data terenkripsi).
- [ ] Simpan berita acara insiden di tiket internal (lihat tabel di [runbook kanonis §4.4](../operations/disaster-recovery-runbook.md)).

### 6.5 Akar masalah dan tindak lanjut

- [ ] Akar masalah teridentifikasi dan tercatat (teknis dan proses).
- [ ] Tindakan pencegahan dibuat sebagai issue dengan pemilik dan tenggat.
- [ ] Runbook ini diperbarui bila ada langkah yang terbukti salah atau tidak lengkap.
- [ ] Drill berikutnya dijadwalkan (lihat §3.4).

---

## 7. Batasan dokumen

- Dokumen ini tidak memberi jaminan RPO/RTO; angka di §1.2 adalah usulan yang harus diuji.
- Drill di §5.1 hanya memverifikasi data tier pada skala dev, bukan skala produksi.
- Sertifikasi ISO 27001 berada di luar lingkup repo; lihat [iso-27001-control-mapping.md](../operations/iso-27001-control-mapping.md).
