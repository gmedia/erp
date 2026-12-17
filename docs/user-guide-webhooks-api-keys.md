# Panduan: Kunci API Terlingkup & Webhook

## Gambaran Umum

Dua halaman di grup **Admin** menghubungkan ERP dengan sistem lain tanpa membagikan akun pengguna:

- **Kunci API** (`/admin/api-keys`): kunci baca-saja untuk sistem eksternal (toko daring, BI, aplikasi mitra) yang mengambil data lewat `/api/external/v1/*`. Halaman ini juga memiliki tab **Kontrak OpenAPI 3.1** untuk menjelajahi dan mengunduh kontrak API eksternal.
- **Webhook** (`/admin/webhooks`): ERP mengirim pemberitahuan bertanda tangan ke alamat HTTPS milik Anda setiap kali peristiwa bisnis terjadi (mis. pesanan penjualan dikonfirmasi).

Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**, alamat `https://integrasi.perusahaan.contoh/webhook`). Sesuaikan dengan domain dan data perusahaan Anda.

## Akses & Izin

| Izin                                   | Kegunaan                                                            |
| -------------------------------------- | ------------------------------------------------------------------- |
| `api_key`                              | Melihat daftar kunci API, log pemakaiannya, dan kontrak OpenAPI 3.1 |
| `api_key.create` / `.edit` / `.delete` | Membuat, mengubah, dan menghapus kunci                              |
| `api_key.rotate`                       | Merotasi (mengganti) secret kunci                                   |
| `api_key.revoke`                       | Mencabut kunci secara permanen                                      |
| `webhook`                              | Melihat endpoint webhook dan log pengirimannya                      |
| `webhook.create` / `.edit` / `.delete` | Membuat, mengubah, dan menghapus endpoint                           |
| `webhook.rotate`                       | Merotasi signing secret                                             |
| `webhook.test`                         | Mengirim ping uji                                                   |
| `webhook.replay`                       | Mengirim ulang pengiriman yang gagal                                |

Menu **Kunci API** dan **Webhook** tampil di grup **Admin** bila Anda memiliki izin dasarnya. Data selalu terbatas pada **perusahaan aktif** dan, bila akun Anda terikat satu cabang, pada cabang tersebut. Data di luar cakupan tidak ditampilkan.

## Kunci API Terlingkup

### Membuat kunci

1. Buka **Admin > Kunci API**, lalu tekan **Tambah**.
2. Isi **Nama kunci** (mis. `Integrasi toko daring`).
3. Pilih **Perusahaan** dan, bila perlu, **Cabang**. Mengganti perusahaan mengosongkan pilihan cabang. Kosongkan cabang agar kunci berlaku untuk semua cabang perusahaan itu.
4. Centang **Lingkup akses** yang dibutuhkan. Lingkup selalu eksplisit; tidak ada lingkup "semua" (`*`).
5. Untuk lingkup produk, pesanan penjualan, faktur pelanggan, dan stok, pilih **Field yang diizinkan**. Bila dibiarkan kosong, kunci memakai daftar field aman bawaan resource itu. Field pribadi (NIK, NPWP, telepon, email, alamat pribadi, rekening bank, gaji) tidak pernah tersedia.
6. Opsional: isi **IP / CIDR yang diizinkan** (satu per baris, mis. `203.0.113.10` atau `198.51.100.0/24`). Bila diisi, permintaan dari IP lain ditolak.
7. Isi **Batas laju** (permintaan per menit, 1 sampai 600; bawaan 60).
8. Opsional: pilih **Tanggal kedaluwarsa**. Kunci yang kedaluwarsa otomatis ditolak.
9. Tekan **Buat kunci**.

### Menyalin kunci (hanya sekali)

Setelah kunci dibuat, muncul jendela **Kunci API dibuat** berisi kunci lengkap berawalan `erp_live_`. Tekan **Salin**, simpan di pengelola rahasia, lalu serahkan ke pemilik integrasi lewat saluran yang aman.

> **Penting:** kunci lengkap hanya ditampilkan **sekali**. Setelah jendela ditutup, ERP hanya menyimpan sidik jari satu arah sehingga kunci tidak dapat dilihat lagi, termasuk oleh admin. Di tabel hanya tampil awalan dan empat karakter terakhir (mis. `erp_live_ab12cd34_********9f3a`). Bila kunci hilang, rotasi kunci untuk mendapat yang baru.

### Membaca tabel

| Kolom               | Arti                                          |
| ------------------- | --------------------------------------------- |
| Nama                | Nama kunci dan awalan/empat karakter akhirnya |
| Perusahaan / Cabang | Cakupan data kunci                            |
| Lingkup             | Lingkup akses yang diberikan                  |
| Batas laju          | Permintaan per menit                          |
| Kedaluwarsa         | Tanggal kedaluwarsa, atau `-` bila tidak ada  |
| Status              | **Aktif**, **Dicabut**, atau **Kedaluwarsa**  |

### Mengubah, merotasi, dan mencabut

Buka menu aksi (tiga titik) pada baris kunci:

- **Ubah**: mengganti nama, cabang, lingkup, field, IP, batas laju, atau tanggal kedaluwarsa. Secret tidak berubah.
- **Rotasi kunci**: membuat secret baru. Kunci lama **langsung tidak berlaku**, jadi siapkan pembaruan integrasi sebelum menekan **Ya, rotasi**. Kunci baru muncul sekali di jendela salin.
- **Cabut kunci**: menonaktifkan kunci secara permanen. Pencabutan tidak dapat dibatalkan; buat kunci baru bila akses perlu dipulihkan.
- **Log pemakaian**: membuka panel berisi permintaan terbaru yang memakai kunci itu (metode, jalur, kode status, IP, durasi, waktu). Log disimpan 90 hari lalu dipangkas otomatis.
- **Hapus**: menghapus kunci beserta log pemakaiannya.

## Memakai API Eksternal v1

Kirim kunci pada setiap permintaan lewat salah satu header berikut:

```http
Authorization: Bearer erp_live_xxxxxxxx_xxxxxxxxxxxxxxxx
X-API-Key: erp_live_xxxxxxxx_xxxxxxxxxxxxxxxx
```

Contoh:

```bash
curl -H "Authorization: Bearer $ERP_API_KEY" \
     -H "Accept: application/json" \
     "https://erp.perusahaan.contoh/api/external/v1/products?per_page=50"
```

| Endpoint                                                                  | Lingkup yang dibutuhkan  |
| ------------------------------------------------------------------------- | ------------------------ |
| `GET /api/external/v1/products` dan `/products/{kode}`                    | `products:read`          |
| `GET /api/external/v1/sales-orders` dan `/sales-orders/{ulid}`            | `sales_orders:read`      |
| `GET /api/external/v1/customer-invoices` dan `/customer-invoices/{nomor}` | `customer_invoices:read` |
| `GET /api/external/v1/stock-on-hand`                                      | `stock:read`             |
| `GET /api/external/v1/subscriptions` dan `/subscriptions/{ulid}`          | `subscriptions:read`     |
| `GET /api/external/v1/production-orders` dan `/production-orders/{ulid}`  | `manufacturing:read`     |
| `GET /api/external/v1/projects` dan `/projects/{ulid}`                    | `projects:read`          |

Semua endpoint bersifat baca-saja. Daftar berhalaman (`per_page` maksimal 100) mengembalikan `data` dan `meta`. Data hanya mencakup perusahaan (dan cabang) milik kunci; rekaman lain dijawab `404`.

### Kode respons

| Kode  | Penyebab                                                                        |
| ----- | ------------------------------------------------------------------------------- |
| `401` | Kunci tidak ada, tidak valid, dicabut, kedaluwarsa, atau perusahaannya nonaktif |
| `403` | IP di luar daftar `IP / CIDR`, atau lingkup kunci tidak mencukupi               |
| `429` | Batas laju per menit terlampaui; tunggu sebanyak header `Retry-After` (detik)   |

Header `X-RateLimit-Limit` dan `X-RateLimit-Remaining` menunjukkan sisa jatah pada menit berjalan.

## Kontrak OpenAPI 3.1 API Eksternal

Halaman **Admin > Kunci API** memiliki tab **Kontrak OpenAPI 3.1** (pada antarmuka berbahasa Inggris: _OpenAPI 3.1 contract_). Tab ini menampilkan kontrak resmi API eksternal v1 dalam format OpenAPI 3.1 yang dapat dijelajahi, diunduh, dan dibagikan kepada tim integrasi atau mitra. Berkas hasil unduhan dapat diimpor ke Postman, Insomnia, atau pembuat klien otomatis (mis. OpenAPI Generator).

Kontrak dibangkitkan otomatis dari kode API dan **hanya memuat endpoint `/api/external/v1/*`**; rute internal ERP tidak pernah ikut. Setiap respons hanya mencantumkan **field aman**, yaitu daftar yang sama dengan pilihan **Field yang diizinkan** pada kunci API, sehingga data pribadi (NIK, NPWP, telepon, email, alamat, rekening bank, gaji) tidak muncul. **Judul kontrak** memakai nama perusahaan dari pengaturan perusahaan Anda. Tab ini tersedia bagi pengguna dengan izin `api_key`, izin yang sama dengan halaman Kunci API.

### Menjelajahi kontrak

1. Buka **Admin > Kunci API**, lalu pilih tab **Kontrak OpenAPI 3.1**. Kontrak baru dimuat saat tab dibuka; selama memuat, tampil kerangka abu-abu.
2. Bagian atas menampilkan **judul kontrak**, **versi OpenAPI** (mis. `OpenAPI 3.1.2`), **jumlah endpoint**, dan **URL dasar** API.
3. Ketik di kolom pencarian untuk menyaring endpoint berdasarkan **path**, **ringkasan**, atau **nama field respons**. Contoh: `outstanding_amount` menemukan endpoint faktur pelanggan. Selama pencarian aktif, jumlah endpoint tampil sebagai `cocok / total`.
4. Tekan baris endpoint untuk membuka atau menutup rinciannya:
    - **Parameter**: tabel `Nama`, `Lokasi` (`path` atau `query`), `Tipe`, dan `Deskripsi`. Parameter yang wajib diberi tanda **wajib**; parameter `path` selalu wajib.
    - **Field respons** `200`: tabel `Field`, `Tipe`, dan `Boleh null` yang mencantumkan seluruh field aman yang dikembalikan endpoint itu. Endpoint daftar membungkus baris dalam `data` dan paginasi dalam `meta`.
    - **Contoh permintaan**: perintah `curl` siap salin dengan header `Authorization: Bearer <api_key>`.

### Mengunduh dan menyalin kontrak

| Tombol                     | Fungsi                                                                          |
| -------------------------- | ------------------------------------------------------------------------------- |
| **Unduh openapi.json**     | Mengunduh seluruh kontrak sebagai berkas `openapi.json`                         |
| **Salin JSON spesifikasi** | Menyalin seluruh isi kontrak (JSON) ke papan klip (clipboard)                   |
| **Salin contoh curl**      | Menyalin contoh perintah `curl` dengan header `Authorization: Bearer <api_key>` |

Ganti `<api_key>` dengan kunci milik integrasi. Kontrak dan contoh `curl` **tidak pernah memuat kunci asli**: kunci lengkap hanya tampil sekali saat dibuat atau dirotasi (lihat **Menyalin kunci (hanya sekali)**). Ikon salin di samping judul **Contoh permintaan** pada setiap endpoint menyalin perintah `curl` khusus endpoint itu.

### Bila tampilan tidak sesuai harapan

| Tampilan                                            | Penyebab & tindakan                                                                                          |
| --------------------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| Pesan **Gagal memuat kontrak OpenAPI**              | Tekan **Coba lagi**. Bila tetap gagal, pastikan akun Anda memiliki izin `api_key` lalu hubungi admin sistem. |
| **Tidak ada endpoint yang cocok dengan pencarian.** | Ubah kata kunci atau tekan **Kosongkan pencarian**.                                                          |

## Webhook Keluar

### Membuat endpoint

1. Buka **Admin > Webhook**, lalu tekan **Tambah**.
2. Isi **Nama endpoint** dan **URL endpoint** (wajib `https://`, mis. `https://integrasi.perusahaan.contoh/webhook`).
3. Pilih **Perusahaan** dan, bila perlu, **Cabang**.
4. Centang **Event yang dilanggani**. Wildcard tidak tersedia.
5. Biarkan **Aktif** menyala, lalu tekan **Buat endpoint**.
6. Salin **signing secret** (berawalan `whsec_`) yang tampil. Seperti kunci API, secret ini **hanya ditampilkan sekali**.

Event yang tersedia: `sales_order.confirmed`, `delivery_order.dispatched`, `customer_invoice.posted`, `customer_invoice.paid`, `subscription.invoiced`, `production_order.completed`, `project.milestone_billed`, dan `intercompany.posted`. Event `webhook.ping` dikirim lewat **Kirim ping uji**.

### Isi dan header pengiriman

ERP mengirim `POST` berformat JSON berisi `event`, `delivery_id`, `timestamp`, `company_id`, dan `data`. Isi `data` hanya memuat field non-pribadi. Header yang menyertai:

| Header              | Isi                                                          |
| ------------------- | ------------------------------------------------------------ |
| `X-ERP-Event`       | Nama event                                                   |
| `X-ERP-Delivery-Id` | ULID pengiriman; pakai sebagai kunci idempotensi di penerima |
| `X-ERP-Timestamp`   | Waktu Unix pengiriman                                        |
| `X-ERP-Signature`   | `t=<timestamp>,v1=<tanda tangan>`                            |

### Memverifikasi tanda tangan HMAC-SHA256

Tanda tangan dihitung atas string `"{timestamp}.{badan JSON mentah}"` dengan signing secret sebagai kunci. Verifikasi memakai **badan mentah** (sebelum di-parse), bandingkan dengan perbandingan waktu-konstan, dan tolak timestamp yang terlalu lama (mis. lebih dari 5 menit) untuk mencegah replay.

```php
$secret    = getenv('WEBHOOK_SIGNING_SECRET');
$body      = file_get_contents('php://input');
$header    = $_SERVER['HTTP_X_ERP_SIGNATURE'] ?? '';

parse_str(str_replace(',', '&', $header), $parts);
$timestamp = (int) ($parts['t'] ?? 0);
$expected  = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

// Selama rotasi, header dapat memuat dua nilai v1; terima bila salah satunya cocok.
preg_match_all('/v1=([a-f0-9]{64})/', $header, $matches);
$valid = false;
foreach ($matches[1] as $signature) {
    $valid = $valid || hash_equals($expected, $signature);
}

if (! $valid || abs(time() - $timestamp) > 300) {
    http_response_code(401);
    exit;
}
http_response_code(200); // jawab 2xx secepatnya, proses di antrean
```

Penerima harus menjawab kode **2xx** dalam 10 detik. Pengalihan (redirect) tidak diikuti.

### Rotasi secret tanpa downtime

1. Buka menu aksi endpoint, pilih **Rotasi secret**, lalu konfirmasi.
2. Salin secret baru dari jendela yang tampil. Jendela itu juga menyebut batas **jendela tenggang** (bawaan 24 jam).
3. Selama jendela tenggang, header `X-ERP-Signature` memuat **dua** nilai `v1`: dari secret baru dan dari secret lama. Perbarui penerima ke secret baru kapan saja dalam masa itu; verifikasi yang menerima salah satu nilai `v1` (seperti contoh di atas) tidak terputus.
4. Di tabel, kolom **Rotasi secret** menampilkan **Dua secret aktif** selama jendela berlangsung. Setelah jendela berakhir, hanya secret baru yang dipakai.

### Aksi endpoint

- **Kirim ping uji**: mengantrekan event `webhook.ping` bertanda tangan; hasilnya terlihat di log pengiriman.
- **Aktifkan ulang endpoint**: tersedia untuk endpoint nonaktif. Menyalakan kembali mereset penghitung gagal beruntun.
- **Log pengiriman**: membuka panel riwayat pengiriman (event, status, status HTTP, jumlah percobaan, galat, waktu) dengan filter status.
- **Ubah / Hapus**: Hapus juga menghapus riwayat pengirimannya.

### Status pengiriman, percobaan ulang, dan dead letter

| Status          | Arti                                             |
| --------------- | ------------------------------------------------ |
| **Menunggu**    | Antre, belum dicoba                              |
| **Terkirim**    | Penerima menjawab 2xx                            |
| **Gagal**       | Percobaan gagal; dijadwalkan ulang otomatis      |
| **Dead letter** | Lima percobaan gagal; tidak dicoba lagi otomatis |

Jeda percobaan ulang: 1 menit, 5 menit, 15 menit, 1 jam, lalu 4 jam. Pengiriman berstatus **Gagal** atau **Dead letter** menampilkan tombol **Kirim ulang** di log pengiriman (perlu izin `webhook.replay`). Pengiriman ulang mengantrekan pengiriman yang sama dari awal; endpoint harus aktif.

**Circuit breaker.** Bila sebuah endpoint gagal **20 kali beruntun**, ERP menonaktifkannya otomatis (status **Circuit breaker**) agar tidak terus membebani penerima. Perbaiki penyebabnya di sisi penerima, pilih **Aktifkan ulang endpoint**, lalu kirim ulang pengiriman yang tertunda dari log.

### Proteksi SSRF

Untuk mencegah ERP dipakai menyerang jaringan internal, alamat webhook ditolak bila:

- tidak memakai `https` (port 443), memuat nama pengguna/kata sandi, atau memakai port lain;
- hostnya tidak dapat di-resolve;
- salah satu alamat IP hasil resolusi (IPv4 maupun IPv6) berada pada rentang privat, loopback, link-local, multicast, atau cadangan lain (mis. `127.0.0.0/8`, `10.0.0.0/8`, `192.168.0.0/16`, `169.254.0.0/16`).

Pemeriksaan diulang **tepat sebelum setiap percobaan kirim** dan IP yang lolos dikunci selama pengiriman, sehingga perubahan DNS setelah pendaftaran tidak dapat mengelabui pemeriksaan. Bila pendaftaran ditolak, galat `webhook.url_*` menjelaskan penyebabnya (lihat `docs/api-error-codes.md`).

## Praktik Baik

- Beri satu kunci per integrasi dan pilih lingkup serta field sekecil mungkin.
- Bagikan berkas `openapi.json` dari tab **Kontrak OpenAPI 3.1** kepada mitra integrasi sebagai acuan pengembangan; berkas itu tidak memuat kunci atau secret.
- Isi daftar **IP / CIDR** untuk integrasi server-ke-server dan atur tanggal kedaluwarsa untuk kunci sementara.
- Rotasi kunci dan secret berkala, atau segera saat ada dugaan kebocoran; cabut kunci yang tidak lagi dipakai.
- Simpan kunci dan secret di pengelola rahasia, bukan di repositori atau chat.
- Jadikan `X-ERP-Delivery-Id` kunci idempotensi di penerima karena pengiriman ulang dapat terjadi.

## Pemecahan Masalah

| Gejala                                 | Penyebab & tindakan                                                                           |
| -------------------------------------- | --------------------------------------------------------------------------------------------- |
| Integrasi menerima `401`               | Kunci salah, dicabut, atau kedaluwarsa. Periksa status di tabel; rotasi atau buat kunci baru. |
| Integrasi menerima `403`               | IP penelepon tidak ada di daftar `IP / CIDR`, atau kunci tidak memiliki lingkup endpoint itu. |
| Integrasi menerima `429`               | Batas laju terlampaui. Kurangi frekuensi atau naikkan **Batas laju** (maks. 600).             |
| Endpoint webhook ditolak saat disimpan | URL melanggar aturan SSRF di atas; gunakan alamat `https` publik.                             |
| Pengiriman terus **Gagal**             | Periksa kolom galat di log pengiriman; pastikan penerima menjawab 2xx dalam 10 detik.         |
| Endpoint berstatus **Circuit breaker** | Perbaiki penerima, lalu **Aktifkan ulang endpoint** dan kirim ulang pengiriman yang tertunda. |
| Kunci atau secret hilang               | Tidak dapat dipulihkan. Lakukan rotasi untuk mendapat yang baru.                              |
