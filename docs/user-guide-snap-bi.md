# Panduan: SNAP BI

## Gambaran Umum

Modul **SNAP BI** menghubungkan ERP dengan layanan perbankan berstandar Bank Indonesia (Standar Nasional Open API Pembayaran). Modul ini menyediakan tiga kemampuan utama:

- **Koneksi bank per perusahaan** — menyimpan alamat layanan, identitas mitra, rekening bank, serta kredensial tulis-saja yang terenkripsi di server.
- **Tarik mutasi intraday** — mengambil baris mutasi dari bank mitra lalu memasukkannya ke rekonsiliasi bank yang masih terbuka.
- **Webhook pembayaran virtual account (VA)** — menerima notifikasi pembayaran dari bank, memverifikasi tanda tangan RSA atau HMAC, dan menyelesaikan `PaymentIntent` yang cocok tanpa memposting jurnal secara liar.

Modul ini tersedia melalui menu **SNAP BI** di sidebar dengan alamat `/snap-bi`. Akses baca memerlukan izin `snap_bi`, pengelolaan koneksi memerlukan `snap_bi.manage`, dan aksi tarik mutasi atau cek saldo memerlukan `snap_bi.sync`.

## Mengelola Koneksi SNAP BI

1. Buka menu **SNAP BI**, lalu pilih **Tambah Koneksi**.
2. Isi **Nama Koneksi** dan pilih **Rekening Bank** yang akan dipakai sebagai rekening kliring.
3. Pilih **Lingkungan** (`Sandbox` atau `Production`) dan isi **Base URL** layanan bank mitra, misalnya `https://sandbox.bank.example.com`.
4. Lengkapi **Nomor Rekening**, **Partner ID**, **Channel ID**, dan **Client ID** sesuai dokumen integrasi dari bank mitra.
5. Pilih **Mode Tanda Tangan Masuk**:
   - `Symmetric HMAC` — bank menandatangani webhook dengan rahasia bersama (`Webhook Secret`).
   - `Asymmetric RSA` — bank menandatangani webhook dengan kunci privatnya; tempel kunci publik bank pada **Bank Public Key (PEM)**.
6. Isi **Client Secret** dan **RSA Private Key (PEM)**. Kedua nilai ini bersifat tulis-saja: setelah disimpan, nilainya tidak pernah dikembalikan oleh API dan hanya ditampilkan sebagai indikator tersimpan saat dialog ubah dibuka.
7. Opsional, batasi sumber webhook pada **Allowed Webhook CIDRs** dengan daftar alamat IP atau rentang CIDR dipisahkan koma, misalnya `203.0.113.0/24, 198.51.100.10`. Bila daftar berisi entri tidak valid, webhook ditolak secara fail-closed.
8. Aktifkan **Aktif** agar koneksi dapat dipakai untuk tarik mutasi dan menerima webhook, lalu pilih **Simpan**.

Saat mengubah koneksi, kosongkan field rahasia bila tidak ingin mengganti nilai yang sudah tersimpan. Nilai yang diisi akan menggantikan nilai lama, sedangkan nilai kosong mempertahankan nilai lama.

## Menarik Mutasi Bank Intraday

1. Pada baris koneksi yang aktif, buka menu aksi lalu pilih **Tarik Mutasi**.
2. Pilih **Rekonsiliasi Bank Terbuka** yang rekeningnya sesuai dengan koneksi. Daftar hanya memuat rekonsiliasi berstatus `in_progress`.
3. Tentukan **Dari Tanggal** dan **Sampai Tanggal**, lalu pilih **Tarik Mutasi**.
4. ERP meminta token B2B ke bank mitra, memanggil endpoint mutasi, lalu menyimpan baris mutasi yang belum ada ke rekonsiliasi terpilih. Baris duplikat dilewati berdasarkan sidik jari baris per perusahaan dan rekening.
5. Ringkasan hasil menampilkan jumlah baris yang diimpor dan jumlah duplikat yang dilewati. Koneksi juga menyimpan waktu sinkron terakhir dan status ringkasnya.

Penarikan mutasi tidak memposting jurnal umum. Pencocokan dan penyelesaian selisih tetap dilakukan di modul **Rekonsiliasi Bank**.

## Webhook Pembayaran Virtual Account

Bank mitra mengirim notifikasi pembayaran VA ke alamat:

```
POST https://erp.example.com/api/webhooks/snap-bi/{ulid-koneksi}/va-payment
```

Alamat ini bersifat publik tanpa sesi pengguna. Perusahaan ditentukan dari ULID koneksi yang aktif, sehingga koneksi nonaktif atau ULID tidak dikenal dijawab `404`. Setiap permintaan wajib membawa header:

- `X-TIMESTAMP` — waktu ISO-8601 dengan zona waktu eksplisit, maksimal selisih 300 detik dari waktu server.
- `X-EXTERNAL-ID` — 1 hingga 36 digit angka.
- `X-SIGNATURE` — tanda tangan atas `POST:path:access_token:sha256(body_termampatkan):timestamp` memakai HMAC-SHA512 (`Symmetric HMAC`) atau RSA-SHA256 (`Asymmetric RSA`).

Alur pemrosesan webhook:

1. Daftar **Allowed Webhook CIDRs** diperiksa bila dikonfigurasi.
2. Tanda tangan diverifikasi terhadap body JSON mentah yang dimampatkan dengan `stdClass`, sehingga urutan kunci dan representasi objek kosong tetap konsisten.
3. Kunci cache per koneksi dan `X-EXTERNAL-ID` mencegah dua permintaan identik diproses bersamaan.
4. Idempotensi dijaga pada dua tingkat: kombinasi `(koneksi, external_id, tanggal_event_wib)` dan kombinasi bisnis `(koneksi, virtual_account_no, payment_request_id)`. Replay yang sama dijawab `200` dengan `responseCode: 2005500`.
5. Bila payload cocok dengan `PaymentIntent` terbuka milik perusahaan yang sama — melalui referensi merchant, referensi bank, atau nomor VA — status pembayaran diselesaikan melalui `SettlePaymentIntentAction`. Bila periode fiskal belum siap, intent masuk karantina `late_period_review` dan tidak ada jurnal yang diposting.
6. Bila tidak ada `PaymentIntent` yang cocok, event disimpan dengan status `processed_unmatched` dan **tidak ada jurnal GL yang dibuat**.

Untuk melihat riwayat notifikasi, buka menu aksi koneksi lalu pilih **Event Webhook**. Panel samping menampilkan ID eksternal, nomor virtual account, ID permintaan pembayaran, status pemrosesan, waktu terima, dan pesan kesalahan bila ada. Status yang mungkin muncul: `Processed`, `Unmatched`, `Period Review`, `Retryable`, dan `Received`.

## Keamanan Kredensial dan Tanda Tangan

- `Client Secret`, `RSA Private Key`, dan `Webhook Secret` disimpan terenkripsi dan disembunyikan dari serialisasi model maupun respons API. Respons hanya memuat indikator boolean seperti `has_client_secret` dan `has_private_key`.
- Kunci privat RSA minimal 2048 bit dan divalidasi sebelum disimpan.
- Base URL koneksi divalidasi terhadap aturan anti-SSRF; hanya HTTPS ke alamat publik yang diizinkan.
- Webhook yang gagal verifikasi tanda tangan, timestamp, atau nomor eksternal dijawab `401` tanpa menulis event maupun mengubah data transaksi.
- Rate limiter khusus webhook SNAP BI membatasi 120 permintaan per menit per kombinasi IP dan ULID koneksi, terpisah dari kuota pengguna internal.

## Pemecahan Masalah

- **Tombol Tambah Koneksi tidak muncul** — pastikan pengguna memiliki izin `snap_bi.manage`.
- **Cek Saldo atau Tarik Mutasi ditolak** — pastikan koneksi aktif, izin `snap_bi.sync` tersedia, dan Base URL lolos validasi alamat publik.
- **Webhook dijawab 401** — periksa kesesuaian mode tanda tangan, `Webhook Secret` atau `Bank Public Key`, format `X-TIMESTAMP`, dan panjang `X-EXTERNAL-ID`.
- **Webhook dijawab 403** — alamat pengirim tidak termasuk `Allowed Webhook CIDRs` atau daftar CIDR berisi entri tidak valid.
- **Event berstatus `Unmatched`** — tidak ada `PaymentIntent` terbuka dengan referensi atau nomor VA tersebut. Periksa referensi pembayaran di bank mitra; event tetap tercatat tanpa jurnal.
- **Event berstatus `Period Review`** — pembayaran sudah tercatat pada intent berstatus `late_period_review` karena periode fiskal belum dibuka. Selesaikan tinjauan periode lalu jalankan replay intent dari modul pembayaran.
