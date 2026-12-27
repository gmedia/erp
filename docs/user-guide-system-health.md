# Panduan: Kesehatan Sistem

Halaman **Kesehatan Sistem** (`/system-health`) membantu admin TI memantau kondisi ERP tanpa perlu membuka terminal. Halaman ini menampilkan status tiap komponen (sehat, peringatan, atau gagal), angka ringkas, riwayat masalah terakhir, dan informasi versi.

## Siapa yang bisa membuka halaman ini

Halaman hanya bisa diakses pengguna yang memiliki izin akses **`system_health`**. Pengguna lain akan melihat pesan akses ditolak. Menu ada di grup **Admin > Kesehatan Sistem**.

## Membaca status

Setiap komponen ditampilkan sebagai kartu dengan tiga kemungkinan status:

| Status         | Arti                                                                                      |
| -------------- | ----------------------------------------------------------------------------------------- |
| **Sehat**      | Pemeriksaan berhasil, nilai berada dalam batas normal.                                    |
| **Peringatan** | Nilai sudah melewati ambang peringatan. Sistem masih berjalan, tetapi perlu diperhatikan. |
| **Gagal**      | Pemeriksaan gagal atau nilai sudah melewati ambang gagal. Perlu tindakan segera.          |

Setiap kartu juga menampilkan angka terkait (misalnya persentase disk) dan waktu pemeriksaan terakhir.

### Komponen yang diperiksa

| Komponen               | Yang diperiksa                                                      |
| ---------------------- | ------------------------------------------------------------------- |
| Database               | Koneksi ke MariaDB, ukuran database, dan jumlah koneksi aktif.      |
| Valkey / Redis         | Respons ping dan memori yang terpakai.                              |
| Object storage         | Menulis, membaca, lalu menghapus berkas kecil di bucket (MinIO/S3). |
| Migrasi                | Apakah ada migrasi yang belum dijalankan.                           |
| Antrian                | Jumlah tugas gagal dan apakah worker masih berjalan.                |
| Scheduler              | Kapan scheduler terakhir berjalan (denyut).                         |
| Disk aplikasi          | Sisa ruang pada storage aplikasi.                                   |
| Konfigurasi produksi   | Peringatan bila mode debug aktif di lingkungan produksi.            |
| Versi                  | Versi aplikasi, PHP, dan Laravel.                                   |
| CPU & memori container | Beban CPU dan pemakaian memori.                                     |

> **Catatan CPU dan memori:** angka ini adalah milik **container** tempat aplikasi berjalan, bukan milik seluruh server host. Angka dapat berbeda dengan yang terlihat di pemantau host.

## Memeriksa sekarang

Tekan tombol **Periksa sekarang** untuk menjalankan seluruh pemeriksaan saat itu juga. Waktu pemeriksaan pada kartu akan diperbarui setelah selesai. Tombol ini dibatasi sekitar 10 kali per menit untuk mencegah pemakaian berlebihan.

Selain itu, sistem memeriksa secara otomatis **setiap 5 menit**.

## Ambang batas

Ambang batas bawaan dapat diubah di **Pengaturan Admin**, pada grup **Kesehatan Sistem**:

| Pengaturan                                   | Bawaan |
| -------------------------------------------- | ------ |
| Disk: peringatan di atas (%)                 | 85     |
| Disk: gagal di atas (%)                      | 95     |
| Memori container: peringatan di atas (%)     | 80     |
| Memori container: gagal di atas (%)          | 95     |
| Antrian: tugas gagal peringatan (jumlah)     | 10     |
| Scheduler: tidak berjalan lebih dari (menit) | 10     |
| Database: koneksi aktif peringatan (jumlah)  | 100    |

Pengaturan ini juga memuat **alamat email admin** untuk menerima notifikasi email.

## Retensi backup

Berapa lama arsip backup disimpan diatur di **Pengaturan Admin > Backup**, bukan di halaman ini.
`backup:clean` memakai nilai tersebut pada pembersihan harian 02:30. Tabel default, rentang, dan
artinya ada di `docs/user-guide-backup.md`.

## Arsip backup

Bagian **Arsip backup** menampilkan arsip backup database yang tersimpan di **object storage utama**
aplikasi: tanggal, ukuran, jumlah arsip, total ukuran, dan arsip terbaru. Daftar tidak mengirim path
disk ke browser.

- Melihat daftar cukup izin `system_health`.
- Tombol **Unduh** hanya tampil bila pengguna memiliki izin `system_health.backup_download`.
  Izin ini tidak diberikan otomatis; admin memberikannya lewat halaman **Permission**.
- Setiap unduhan dicatat di **Security Log** (pengguna, arsip, waktu, alamat IP).
- Respons unduhan privat dan tidak di-cache. **Arsip berisi seluruh database, termasuk data pribadi
  dan hash password**, jadi simpan berkas unduhan di tempat aman.

## Notifikasi

Notifikasi dikirim **sekali setiap kali status sebuah komponen berubah** ke peringatan atau gagal, dan juga saat komponen kembali pulih. Dengan begitu notifikasi tidak dikirim berulang untuk masalah yang sama.

Notifikasi dikirim dalam tiga bentuk:

- **Notifikasi di dalam aplikasi** untuk pengguna yang memiliki izin akses `system_health`.
- **Email** ke alamat admin yang diatur di Pengaturan Admin.
- **Webhook HTTPS eksternal** bila dikonfigurasi lewat variabel lingkungan (lihat bagian berikut).

## Webhook peringatan HTTPS eksternal

Transisi status komponen dan kegagalan backup terjadwal dapat dikirim ke endpoint webhook HTTPS
milik perusahaan. Fitur ini dikonfigurasi lewat variabel lingkungan, bukan lewat Pengaturan Admin,
dan tidak menambah baris `settings` maupun migrasi database.

| Variabel lingkungan                           | Arti                                        | Bawaan |
| --------------------------------------------- | ------------------------------------------- | ------ |
| `SYSTEM_HEALTH_ALERT_WEBHOOK_URL`             | URL webhook tujuan; kosong berarti nonaktif | kosong |
| `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET`          | Secret HMAC-SHA256; kosong berarti nonaktif | kosong |
| `SYSTEM_HEALTH_ALERT_WEBHOOK_TIMEOUT_SECONDS` | Batas waktu kirim, dikunci 1–10 detik       | `10`   |

- Webhook status komponen hanya dikirim saat status komponen berubah (memburuk atau pulih), sama
  seperti notifikasi dalam aplikasi dan email. Status yang tidak berubah tidak dikirim ulang.
- Kegagalan backup terjadwal dikirim terpisah oleh `SystemHealthBackupFailureNotifier` sebagai event
  `system_health.backup.failed` setiap kali backup gagal, selama URL dan secret webhook diisi.
  Event ini terpisah dari `system_health.status.changed`.
- Pengiriman berjalan di antrean `default` setelah transaksi database selesai. Kegagalan 5xx atau
  koneksi dicoba ulang secara terbatas; kegagalan 4xx tidak dicoba ulang. Kegagalan webhook tidak
  menghalangi notifikasi dalam aplikasi atau email.
- URL wajib publik, memakai skema **HTTPS** pada port **443**, dan tanpa kredensial di URL. Guard
  SSRF menolak alamat loopback, RFC1918, link-local/metadata cloud, serta port lain. Pengalihan
  (redirect) tidak diikuti dan protokol dikunci ke HTTPS.
- Header yang dikirim: `Content-Type: application/json`, `X-ERP-Event` (`system_health.status.changed`
  atau `system_health.backup.failed`), `X-ERP-Delivery-Id`, `X-ERP-Timestamp`, dan
  `X-ERP-Signature: t=<timestamp>,v1=<hmac-sha256>`. Tanda tangan dihitung atas
  `"<timestamp>.<body JSON>"` memakai `SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET`. Penerima wajib
  memverifikasi HMAC secara constant-time dan menolak timestamp yang sudah usang.
- Payload JSON berisi `event`, `delivery_id`, `timestamp`, `check`, `previous_status`,
  `current_status`, `title`, `message`, dan `occurred_at`. Judul dan pesan sudah disaring dari URL,
  kredensial, path berkas, alamat IPv4, dan alamat IPv6. Untuk `system_health.backup.failed`, nilai
  `check` adalah `backup`, `previous_status` adalah `null`, dan `current_status` adalah `failed`.
- Pemeriksaan backup memakai nama cek `backup`. Notifikasi kegagalan backup terjadwal tetap
  ditangani oleh `SystemHealthBackupFailureNotifier`; bila webhook dikonfigurasi, notifier juga
  mengirim event `system_health.backup.failed` tanpa mengubah notifikasi dalam aplikasi dan email.

### Contoh Verifikasi Tanda Tangan Penerima

Gunakan **badan permintaan mentah** (sebelum JSON di-parse), periksa `X-ERP-Timestamp` agar tidak
lebih tua dari 300 detik, lalu bandingkan HMAC-SHA256 atas `"{timestamp}.{rawBody}"` secara
constant-time:

```php
$secret    = (string) getenv('SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET');
$rawBody   = file_get_contents('php://input');
$timestamp = (int) ($_SERVER['HTTP_X_ERP_TIMESTAMP'] ?? 0);
$header    = (string) ($_SERVER['HTTP_X_ERP_SIGNATURE'] ?? '');

preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $header, $parts);
$signedAt  = (int) ($parts[1] ?? 0);
$provided  = $parts[2] ?? '';
$expected  = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);

$fresh = $timestamp > 0 && abs(time() - $timestamp) <= 300;
$valid = $fresh && $signedAt === $timestamp && hash_equals($expected, $provided);

if (! $valid) {
    http_response_code(401);
    exit;
}

http_response_code(200); // jawab 2xx secepatnya, proses di antrean
```

## Keamanan data

Halaman ini sengaja tidak menampilkan kata sandi, isi berkas `.env`, kredensial, atau host/IP internal secara lengkap. Pesan galat sudah disaring sebelum ditampilkan.

## Memantau dari luar aplikasi

Halaman ini dan webhook hanya bisa memberi tahu saat **aplikasi masih berjalan**. Jika scheduler,
antrean, atau MariaDB mati, pemeriksaan kesehatan dan pengiriman webhook juga ikut berhenti.

Karena itu, **wajib** memasang monitor eksternal di luar server ERP, misalnya **Uptime Kuma**, yang
memeriksa endpoint **`/up`** secara berkala dan mengirim peringatan bila ERP tidak merespons. Jangan
mengandalkan webhook kesehatan sistem sebagai satu-satunya alarm ketersediaan.

## Versi aplikasi

Bagian versi menampilkan versi aplikasi, PHP, dan Laravel yang sedang berjalan. Informasi ini membantu saat melaporkan masalah ke tim pengembang.

## Metrik Sumber Daya

Panel **Metrik** di bawah kartu kesiapan dan komponen menampilkan ringkasan sumber daya untuk pengguna berizin `system_health`:

- **KPI utama**: thread database yang sedang berjalan / terhubung dibanding batas maksimum koneksi, rasio hit *buffer pool* InnoDB, total pekerjaan antrean yang menunggu beserta jumlah `failed_jobs`, dan persentase pemakaian disk penyimpanan.
- **Detail basis data**: ukuran database, *row lock waits*, *slow queries*, dan lima tabel terbesar (nama tabel dan ukuran).
- **Antrean, cache, PHP, disk, dan backup**: jumlah pekerjaan tertunda per antrean (`default`, `high`, `assistant`), memori dan *evicted keys* cache bila memakai Redis/Valkey (ditampilkan sebagai `-` bila backend cache bukan Redis/Valkey), versi PHP, batas memori, OPcache, ruang disk kosong/total, serta jumlah dan umur arsip backup terbaru.

Data metrik diambil dari API `GET /api/system-health/metrics` yang hanya membutuhkan izin `system_health`, di-cache singkat selama 20 detik di server, dan disegarkan otomatis tiap 30 detik atau lewat tombol **Muat ulang metrik**. Halaman ini tidak mengirim alamat IP internal maupun path folder server ke peramban. Angka `-` berarti sumber metrik tersebut sedang tidak tersedia, bukan nol.
