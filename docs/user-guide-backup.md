# Panduan: Pencadangan & Pemulihan

Panduan ini menjelaskan pencadangan otomatis database, cara memeriksa statusnya di halaman **Kesehatan Sistem**, dan langkah pemulihan. Jadwal ada di `routes/console.php`; retensi diatur dari **Pengaturan Admin > Backup** dengan default di `config/backup.php`.

## 1. Apa yang dicadangkan

| Bagian | Cara | Keterangan |
|---|---|---|
| Database | `backup:run` (dump MariaDB) | Dimasukkan ke arsip setiap hari. |

Berkas di bucket object storage (upload, export, foto) **tidak** ikut dicadangkan (#694). Ketahanan berkas itu ditangani oleh layanan object storage sendiri, bukan oleh arsip aplikasi. Arsip hanya berisi folder `db-dumps/`.

## 2. Jadwal

| Waktu (server) | Perintah | Fungsi |
|---|---|---|
| 01:30 | `backup:run` | Cadangkan DB ke disk `backups`. |
| 02:30 | `backup:clean` | Terapkan retensi. |

Jadwal memakai scheduler Laravel: pastikan `schedule:run` berjalan tiap menit (lihat cek Kesehatan **Scheduler**).

## 3. Tujuan (disk)

- Disk `backups` mengikuti **object storage utama** aplikasi (`FILESYSTEM_DISK`, biasanya `s3`) sehingga container **scheduler** (penulis) dan **web** (pembaca daftar/unduhan) memakai bucket yang sama tanpa volume bersama.
- Di lingkungan lokal/test dengan `FILESYSTEM_DISK=local`, disk memakai `BACKUP_LOCAL_ROOT` (bawaan `storage/app/backups`).
- Jangan memakai bucket terpisah atau volume lokal tambahan pada service web: keputusan pemilik 2026-12-01 adalah arsip mengikuti object storage utama.
- Pastikan `FILESYSTEM_DISK` dan kredensial `AWS_*` sama di service `app`, `queue`, dan `scheduler`.

## 4. Retensi

Retensi diatur dari aplikasi di **Pengaturan Admin > Backup** (perlu izin `admin_setting.edit`). Nilai default sama dengan `config/backup.php` bagian `cleanup.default_strategy`, sehingga perilaku tidak berubah setelah pembaruan. Bila baris setting belum ada, aplikasi memakai default tersebut.

| Pengaturan | Default | Rentang | Arti |
|---|---|---|---|
| Simpan semua backup (hari) | 7 | 1–90 | Semua arsip dalam N hari terakhir disimpan. |
| Simpan backup harian (hari) | 16 | 1–365, minimal sama dengan simpan semua | Setelah periode simpan semua, satu arsip per hari. |
| Simpan backup mingguan (minggu) | 8 | 0–104 | Setelah periode harian, satu arsip per minggu. |
| Simpan backup bulanan (bulan) | 4 | 0–60 | Setelah periode mingguan, satu arsip per bulan. |
| Simpan backup tahunan (tahun) | 2 | 0–10 | Setelah periode bulanan, satu arsip per tahun. |
| Batas penyimpanan (MB) | 5000 | 100–100000 | Bila total arsip melebihi batas, arsip tertua dihapus sampai di bawah batas. |

`backup:clean` berjalan setiap hari 02:30 dan memakai nilai tersimpan di Pengaturan Admin. Perubahan berlaku pada pembersihan berikutnya; arsip terbaru tidak pernah dihapus.

## 5. Enkripsi arsip

- Enkripsi hanya aktif bila `BACKUP_ARCHIVE_PASSWORD` diisi di `.env` server. Kata sandi **tidak** ditulis ke repo, PR, atau issue.
- Simpan kata sandi di pengelola kata sandi. Tanpa kata sandi itu, arsip terenkripsi tidak bisa dibuka.

## 6. Cek Kesehatan "Backup terakhir"

Halaman **Kesehatan Sistem** menampilkan kartu **Backup terakhir**:

- Gagal bila belum ada arsip, arsip terakhir lebih dari **26 jam**, atau berukuran 0 byte.
- Gagal bila tujuan tidak dapat dijangkau; pesan tidak menampilkan jalur atau kredensial.
- Kegagalan pencadangan dikirim sebagai notifikasi dalam aplikasi dan email ke alamat administrator (pengaturan admin).

## 7. Unduh arsip dari aplikasi

- Halaman **Kesehatan Sistem > Arsip backup** menampilkan tanggal, ukuran, dan tombol **Unduh** untuk setiap arsip. Daftar arsip tidak mengirim path disk ke browser.
- Melihat daftar cukup izin `system_health`; mengunduh memerlukan izin tambahan `system_health.backup_download` yang diberikan admin lewat halaman **Permission** (tidak otomatis).
- Setiap unduhan dicatat di **Security Log** (pengguna, arsip, waktu, alamat IP).
- Respons unduhan bersifat privat dan tidak di-cache (`Cache-Control: private, no-store`).
- **Peringatan:** arsip berisi seluruh database, termasuk data pribadi dan hash password. Simpan berkas unduhan di tempat aman dan hapus setelah dipakai.

## 8. Pemulihan (langkah demi langkah)

> Lakukan pemulihan di **server uji** atau database sementara dulu. Jangan menimpa database produksi tanpa rencana.

1. **Ambil arsip.** Buka **Kesehatan Sistem > Arsip backup** lalu klik **Unduh** (perlu izin `system_health.backup_download`). Untuk akses server, berkas ada di disk `backups` (object storage utama, folder `<nama-app>/`).
2. **Buka arsip.** Jika terenkripsi, gunakan `BACKUP_ARCHIVE_PASSWORD` yang tersimpan (ekstrak dengan kata sandi).
3. **Ekstrak dump.** Berkas `db-dumps/mariadb-<koneksi>.sql.gz`:
   ```bash
   gunzip -c db-dumps/mariadb-laravel.sql.gz > /tmp/restore.sql
   ```
4. **Buat database tujuan** (oleh pengguna dengan hak `CREATE`):
   ```bash
   ./vendor/bin/sail exec -T mariadb mariadb -u<admin> -p -e "CREATE DATABASE erp_restore_test"
   ```
5. **Impor dump:**
   ```bash
   ./vendor/bin/sail exec -T mariadb mariadb -u<admin> -p erp_restore_test < /tmp/restore.sql
   ```
6. **Verifikasi.** Bandingkan jumlah baris tabel inti (`users`, `branches`, `assets`, `journal_entries`, `approval_requests`) dengan database asli.
7. **Bersihkan.** Hapus database uji dan salinan dump setelah verifikasi.

## 9. Batasan yang diketahui

- Berkas object storage tidak termasuk arsip; pemulihan berkas bergantung pada layanan object storage.
- Uji pemulihan sudah dijalankan sekali pada salinan DB (MariaDB Sail): dump dari `backup:run --only-db` diimpor ke database sementara lalu jumlah baris 5 tabel inti (`users` 8, `branches` 4, `assets` 15, `journal_entries` 44, `approval_requests` 20) sama dengan database asli. Database sementara sudah dihapus.
- Panduan pemulihan ini belum mencakup pemulihan ke server produksi otomatis.
