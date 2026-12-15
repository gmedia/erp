# Panduan: Marketplace

> Panduan ini mencakup modul **Marketplace** (Track 6C): koneksi penyedia marketplace per
> perusahaan, pemetaan produk ERP ke ID produk/SKU eksternal, sinkronisasi stok/harga/pesanan,
> penerimaan webhook, log sinkronisasi, serta pembatasan akses lintas perusahaan dan cabang.
> Data demo tersedia lewat seeder `DemoMarketplaceSeeder` (lihat bagian **Data Demo**).

## Gambaran Umum

Modul Marketplace menghubungkan ERP dengan penyedia marketplace eksternal (Shopee, Tokopedia,
Lazada, TikTok Shop, atau penyedia lain) melalui koneksi per perusahaan. Setiap koneksi menyimpan
kredensial API dan rahasia webhook secara terenkripsi, memetakan produk ERP ke ID produk/SKU
eksternal, dan mencatat jejak sinkronisasi stok, harga, serta pesanan.

Integrasi penyedia bersifat opsional: adapter marketplace dipasang sebagai paket atau konfigurasi
terpisah. Tanpa adapter, koneksi tetap dapat dikelola dan diuji, tetapi sinkronisasi akan
melaporkan bahwa penyedia belum didukung (`marketplace.sync_failed`).

Setiap koneksi terikat pada **perusahaan aktif** dan opsional **cabang**. Data milik perusahaan
atau cabang lain tidak pernah muncul di daftar dan tidak dapat diakses lewat URL langsung.

| Status Koneksi | Arti |
|---|---|
| Aktif | Koneksi dapat diuji, disinkronkan, dan menerima webhook |
| Nonaktif | Koneksi tersimpan tetapi uji koneksi gagal, sinkronisasi ditolak, dan webhook diabaikan (404) |

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `marketplace_connection` | Membuka daftar/detail koneksi, pemetaan produk, dan log sinkronisasi |
| `marketplace_connection.create` | Menambah koneksi dan pemetaan produk |
| `marketplace_connection.edit` | Mengubah koneksi, menguji koneksi, dan mengubah pemetaan produk |
| `marketplace_connection.delete` | Menghapus koneksi dan pemetaan produk |
| `marketplace_connection.sync` | Memicu sinkronisasi stok, harga, dan pesanan secara manual |
| `view_all_branches` | Melihat dan mengelola koneksi seluruh cabang dalam perusahaan aktif |

Catatan penting:

- Semua endpoint terautentikasi memerlukan izin induk `marketplace_connection`. Izin aksi
  (`.create` / `.edit` / `.delete` / `.sync`) diperiksa di server, bukan hanya disembunyikan di
  antarmuka.
- Pengguna tanpa izin induk menerima **403** `permission.denied`.
- Pengguna tanpa izin aksi tetap dapat membaca daftar/detail, tetapi permintaan tulis atau
  sinkronisasi ditolak **403**.
- Pengguna tanpa `view_all_branches` hanya melihat koneksi cabangnya. Koneksi cabang lain dalam
  perusahaan yang sama menghasilkan **404**; koneksi perusahaan lain menghasilkan **403**
  `company.scope_forbidden`.
- Pengguna dengan `view_all_branches` tetap dibatasi pada perusahaan aktif dan tidak dapat
  memindahkan koneksi ke cabang perusahaan lain.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| Koneksi Marketplace | `/marketplace/connections` | Daftar, tambah, ubah, uji, dan hapus koneksi marketplace |
| Detail Koneksi | `/marketplace/connections/{ulid}` | Pemetaan produk, log sinkronisasi, dan pemicu sinkronisasi manual |

Menu Marketplace tampil bila pengguna memiliki izin `marketplace_connection`. Tombol aksi mengikuti
izin turunan: `marketplace_connection.create`, `marketplace_connection.edit`,
`marketplace_connection.delete`, dan `marketplace_connection.sync`.

---

## Koneksi Marketplace

Halaman **Koneksi Marketplace** menampilkan daftar koneksi dengan kolom nama, penyedia, status
aktif, waktu sinkronisasi terakhir, dan aksi. Gunakan pencarian serta filter penyedia/status untuk
mempersempit daftar. Parameter `per_page` dibatasi 1 sampai 100.

### Menambah dan Mengubah Koneksi

1. Buka **Koneksi Marketplace** (`/marketplace/connections`).
2. Klik **Tambah Koneksi**.
3. Pilih **Penyedia**, isi **Nama Koneksi**, dan opsional pilih **Cabang**.
4. Isi **Kredensial API** sesuai penyedia:
   - Shopee: Partner ID, Partner Key, Shop ID
   - Tokopedia: Client ID, Client Secret
   - Lazada: App Key, App Secret, Access Token
   - TikTok Shop: App Key, App Secret, Shop Cipher
   - Lainnya: API Key, API Secret
5. Isi **Webhook Secret** bila webhook penyedia diaktifkan.
6. Atur **Pengaturan Sinkronisasi** (stok, harga, pesanan) dan toggle **Aktif**.
7. Klik **Simpan**.

Aturan koneksi:

- Nama koneksi wajib unik per **perusahaan + penyedia** (422 `marketplace.connection_name_unique`).
- Kredensial dan webhook secret bersifat **write-only**: nilainya tidak pernah ditampilkan kembali
  setelah disimpan. API hanya mengembalikan penanda `has_credentials` dan `has_webhook_secret`.
- Saat mengubah koneksi, biarkan field kredensial/webhook secret kosong untuk mempertahankan nilai
  yang tersimpan. Nilai kredensial yang dikirim akan digabung dengan kredensial lama.
- Kredensial dan webhook secret disimpan terenkripsi di basis data (cast `encrypted`) dan tidak
  pernah ikut serialisasi model, respons API, maupun log sinkronisasi.
- Kunci konfigurasi yang tampak sensitif (mengandung `secret`, `token`, `password`, `credential`,
  atau berakhiran `_key`) disaring dari respons API.

### Menguji Koneksi

Buka menu aksi koneksi lalu pilih **Uji Koneksi**, atau gunakan tombol **Uji Koneksi** pada dialog
ubah/detail. Hasil uji ditampilkan sebagai notifikasi berhasil atau gagal.

- Endpoint: `POST /api/marketplace/connections/{ulid}/test-connection`.
- Memerlukan izin `marketplace_connection.edit`.
- Koneksi nonaktif, penyedia tanpa adapter, atau adapter yang melempar galat akan menghasilkan
  `connected: false` tanpa mengubah data.

### Menghapus Koneksi

Pilih **Hapus** pada menu aksi koneksi, lalu konfirmasi. Penghapusan koneksi juga menghapus
pemetaan produk, pemetaan pesanan, dan log sinkronisasinya (cascade).

---

## Pemetaan Produk

Halaman detail koneksi memiliki tab **Pemetaan Produk** untuk menghubungkan produk ERP dengan ID
produk/SKU eksternal pada koneksi tersebut.

1. Klik **Tambah Pemetaan**.
2. Pilih **Produk** ERP melalui pencarian.
3. Isi **ID Produk Eksternal** (wajib unik per koneksi) dan opsional **SKU Eksternal**.
4. Atur toggle **Aktif** lalu klik **Simpan**.
5. Gunakan menu aksi baris untuk **Ubah** atau **Hapus** pemetaan.

Aturan pemetaan:

- Produk yang dipetakan harus berasal dari perusahaan yang sama dengan koneksi (422
  `marketplace.product_company_mismatch`).
- `external_product_id` unik per koneksi, tetapi boleh sama pada koneksi berbeda.
- Pencarian pemetaan mencakup nama/kode produk, ID produk eksternal, dan SKU eksternal.
- Hanya pemetaan berstatus **Aktif** yang diproses saat sinkronisasi stok/harga dan pencocokan item
  pesanan masuk.
- Pemetaan selalu diakses melalui koneksi induknya; ULID pemetaan milik koneksi lain ditolak 404.

---

## Sinkronisasi Stok, Harga, dan Pesanan

Tombol **Sinkron Stok**, **Sinkron Harga**, dan **Sinkron Pesanan** pada header detail memicu
sinkronisasi manual. Hasilnya ditampilkan sebagai ringkasan notifikasi (jumlah berhasil/gagal untuk
stok dan harga, jumlah ditarik/diimpor untuk pesanan), dan log baru langsung muncul di tab
**Log Sinkronisasi**.

| Pemicu | Endpoint | Ringkasan |
|---|---|---|
| Sinkron Stok | `POST /api/marketplace/connections/{ulid}/sync-stock` | `total`, `success`, `failed`, `results` |
| Sinkron Harga | `POST /api/marketplace/connections/{ulid}/sync-prices` | `total`, `success`, `failed`, `results` |
| Sinkron Pesanan | `POST /api/marketplace/connections/{ulid}/sync-orders` | `fetched`, `imported`, `mappings` |

Aturan sinkronisasi:

- Memerlukan izin `marketplace_connection.sync`.
- Parameter `limit` (opsional) membatasi jumlah pemetaan per panggilan, rentang 1 sampai 500;
  default mengikuti `marketplace.sync_batch_size` (50).
- **Stok** dihitung dari baris `stock_movements` terbaru per produk+gudang (`balance_after` sesuai
  urutan `moved_at`, `id`) pada gudang cabang koneksi (atau seluruh cabang perusahaan bila koneksi
  tidak terikat cabang). Nilai pecahan dibulatkan ke bawah dan tidak pernah negatif.
- **Harga** diambil dari `products.selling_price` produk ERP.
- **Pesanan** ditarik lewat adapter (`fetchOrders`), lalu diimpor secara idempoten. Item yang belum
  memiliki pemetaan produk tidak menggagalkan impor; item dilewati dan dicatat di
  `unmapped_items`. Bila tidak ada item yang terpetakan, pemetaan pesanan tetap dibuat dengan
  `sales_order_id = null` dan log berstatus `failed`.
- Kegagalan per item dicatat sebagai log `failed` dan tidak menghentikan item lain. Kegagalan
  fetch pesanan dicatat sebagai log `failed` dan endpoint mengembalikan **422**
  `marketplace.sync_failed`.
- Koneksi nonaktif atau penyedia tanpa adapter ditolak **422** `marketplace.sync_failed` sebelum
  ada data yang ditulis.
- `last_synced_at` koneksi diperbarui saat sinkronisasi stok/harga memiliki minimal satu item
  berhasil atau saat pesanan berhasil diproses.

### Impor Pesanan Marketplace

Pesanan masuk (dari webhook atau tarik pesanan) dinormalisasi oleh adapter ke bentuk kanonis:

- `external_order_id` wajib unik per koneksi (1–255 karakter).
- Pelanggan dicocokkan berdasarkan email di cabang koneksi, lalu nomor telepon; bila tidak ada,
  pelanggan baru dibuat di cabang koneksi. Email sintetis dipakai bila email sudah dipakai cabang
  lain agar isolasi cabang tetap terjaga.
- Sales order dibuat di perusahaan dan cabang koneksi dengan status draf, mata uang IDR.
- Pengiriman ulang pesanan eksternal yang sama memperbarui pemetaan yang ada tanpa membuat sales
  order atau pelanggan kedua (`duplicate: true` pada payload log).

---

## Webhook Marketplace

Penyedia marketplace dapat mengirim pesanan langsung ke endpoint publik:

```
POST /api/webhooks/marketplace/{ulid}
Content-Type: application/json
```

Karakteristik webhook:

- **Tanpa sesi/auth pengguna.** ULID koneksi menentukan perusahaan; verifikasi dilakukan per
  koneksi oleh adapter penyedia (mis. HMAC atas body mentah dengan `webhook_secret` koneksi).
  Koneksi tanpa `webhook_secret` ditolak **401** dan adapter wajib fail-closed.
- Tanda tangan tidak valid, tidak ada, atau memakai rahasia koneksi lain ditolak **401**
  `Unauthorized.` tanpa menulis sales order, pelanggan, pemetaan, maupun log.
- Koneksi nonaktif, ULID tidak dikenal, atau penyedia tanpa adapter menghasilkan **404** tanpa efek
  samping.
- Payload JSON mentah diteruskan ke adapter `parseOrderWebhook()`. Body bukan JSON valid atau
  skalar diperlakukan sebagai payload kosong (`processed: 0`).
- Respons sukses: `{"status":"ok","processed":<jumlah pesanan>}`.
- Kegagalan pemrosesan internal menghasilkan **500** `Webhook processing failed.` dan log
  `failed` (tanpa membocorkan detail internal ke klien).
- Endpoint dibatasi rate limiter `marketplace-webhooks` sebesar **120 permintaan/menit** per
  IP + ULID koneksi.
- Impor webhook idempoten per `(koneksi, external_order_id)`: pengiriman ulang tidak membuat
  pesanan ganda.

---

## Log Sinkronisasi

Tab **Log Sinkronisasi** menampilkan riwayat sinkronisasi masuk/keluar untuk koneksi, lengkap
dengan filter dan paginasi.

| Kolom | Keterangan |
|---|---|
| Waktu | Waktu log dibuat (`created_at`) |
| Arah | `inbound` (Masuk) atau `outbound` (Keluar) |
| Entitas | `order` (Pesanan), `stock` (Stok), atau `price` (Harga) |
| Status | `pending` (Menunggu), `success` (Berhasil), atau `failed` (Gagal) |
| Pesan | Ringkasan kegagalan atau informasi tambahan |

Filter yang tersedia:

- **Arah**: semua, masuk, keluar.
- **Status**: semua, menunggu, berhasil, gagal.
- **Jenis Entitas**: semua, pesanan, stok, harga.
- **Tanggal Dari / Sampai** lewat API (`date_from`, `date_to`, format `YYYY-MM-DD`).
- Paginasi standar (`page`, `per_page` 1–100).

Log selalu dibatasi pada koneksi yang diminta dan koneksi tersebut harus berada dalam cakupan
perusahaan/cabang pengguna. Payload log tidak memuat kredensial atau webhook secret.

---

## Batas & Keamanan

| Batas / Kontrol | Nilai |
|---|---|
| Batch sinkronisasi stok/harga | Default 50, maksimum keras 500 |
| Rentang `limit` API sinkronisasi | 1–500 |
| Rate limit webhook | 120/menit per IP + ULID |
| Panjang `external_order_id` | 1–255 karakter |
| Panjang `external_product_id` / `external_sku` | Maksimum 255 karakter |
| Panjang `webhook_secret` | Maksimum 2000 karakter |
| Ukuran `per_page` daftar | 1–100 |
| Kunci URL publik | ULID 26 karakter (`{connection}`, `{mapping}`) |
| Enkripsi | `credentials` dan `webhook_secret` terenkripsi di basis data |

- Semua route terautentikasi memakai ULID publik; ID numerik tidak dipakai di URL.
- Record milik perusahaan lain ditolak **403** `company.scope_forbidden`; record cabang lain dalam
  perusahaan yang sama ditolak **404**.
- Kredensial dan webhook secret tidak pernah dikembalikan API resource; hanya boolean
  `has_credentials` / `has_webhook_secret`. Konfigurasi dengan kunci sensitif disaring.
- Webhook publik tidak memakai sesi pengguna dan tidak dapat membaca data perusahaan lain karena
  verifikasi tanda tangan dilakukan terhadap rahasia koneksi tujuan.
- Menghapus koneksi menghapus pemetaan produk, pemetaan pesanan, dan log sinkronisasi terkait.
- Perusahaan/cabang yang masih dipakai koneksi tidak dapat dihapus (`restrictOnDelete`).

---

## Data Demo

Seeder `DemoMarketplaceSeeder` (dipanggil dari `DatabaseSeeder`) mengisi data realistis agar alur
utama dapat dicoba. Seeder bersifat **idempoten**: menjalankannya ulang tidak menambah baris dan
tidak menghapus data lain.

| Data | Jumlah | Isi |
|---|---|---|
| Koneksi marketplace | 2 | Shopee (`Toko Resmi Nusantara`) dan Tokopedia (`Toko Resmi Andalan`), keduanya aktif |
| Pemetaan produk | 7 | 4 pemetaan Shopee (1 nonaktif) dan 3 pemetaan Tokopedia dari katalog produk demo |
| Pemetaan pesanan | 5 | Status `paid`, `shipped`, `delivered`, `processing`; 4 tertaut ke sales order demo, 1 belum tertaut |
| Log sinkronisasi | 11 | Arah masuk/keluar, entitas pesanan/stok/harga, status `pending`, `success`, dan `failed` |

Kredensial dan webhook secret pada data demo hanya berupa nilai placeholder yang tersimpan
terenkripsi — bukan kredensial penyedia nyata. Perusahaan dan cabang diturunkan dari data demo
yang sudah ada, tanpa nama brand atau tenant yang di-hardcode.

### Cara memeriksa data demo

Setelah `migrate:fresh --seed`:

- Buka `/marketplace/connections`; daftar memuat dua koneksi dengan penyedia **Shopee** dan
  **Tokopedia** berstatus **Aktif**.
- Buka **Detail** pada salah satu koneksi; tab **Pemetaan Produk** menampilkan produk ERP beserta
  ID produk/SKU eksternalnya, dan tab **Log Sinkronisasi** menampilkan log dengan status
  **Menunggu**, **Berhasil**, dan **Gagal**.
- Jalankan seeder dua kali (`sail artisan db:seed --class=DemoMarketplaceSeeder`); jumlah koneksi,
  pemetaan, dan log tidak berubah.

---

## Pemecahan Masalah

| Gejala | Kode / Penyebab Umum | Solusi |
|---|---|---|
| Tidak bisa membuka halaman atau API | 403 `permission.denied` | Minta admin memberikan izin `marketplace_connection` |
| Tombol tambah/ubah/hapus/sinkron tidak muncul | Tidak ada izin turunan | Minta admin menambahkan `.create`, `.edit`, `.delete`, atau `.sync` |
| Data tidak ditemukan | 404 | Koneksi/pemetaan berada di cabang lain atau ULID tidak dikenal |
| Akses ditolak | 403 `company.scope_forbidden` | Koneksi milik perusahaan lain; periksa perusahaan aktif |
| Nama koneksi ditolak | 422 `marketplace.connection_name_unique` | Gunakan nama lain untuk penyedia yang sama di perusahaan ini |
| Produk ditolak saat dipetakan | 422 `marketplace.product_company_mismatch` | Pilih produk dari perusahaan yang sama dengan koneksi |
| Sinkronisasi gagal | 422 `marketplace.sync_failed` | Pastikan koneksi aktif dan adapter penyedia terpasang/terdaftar |
| Uji koneksi mengembalikan `connected: false` | Koneksi nonaktif, adapter belum terpasang, atau kredensial tidak valid | Aktifkan koneksi, pasang adapter, dan periksa kredensial |
| Webhook ditolak | 401 `Unauthorized.` | Periksa `webhook_secret` koneksi dan perhitungan tanda tangan atas body mentah |
| Webhook mengembalikan 404 | Koneksi nonaktif, ULID salah, atau penyedia tanpa adapter | Periksa status koneksi, ULID, dan adapter penyedia |
| Webhook mengembalikan 500 | Gagal memproses payload | Periksa log sinkronisasi berstatus `failed` dan pesan galat adapter |
| Log berstatus gagal | Penolakan penyedia, item belum terpetakan, atau gagal fetch | Buka tab **Log Sinkronisasi**, baca kolom **Pesan**, lalu perbaiki pemetaan/koneksi |
| Stok yang dikirim 0 | Tidak ada pemetaan aktif atau tidak ada mutasi stok di gudang cakupan | Periksa pemetaan aktif dan mutasi stok cabang/gudang |
| Pesanan yang sama tidak membuat sales order baru | Perilaku idempoten (`duplicate: true`) | Bukan galat; pemetaan yang ada diperbarui |
| Tombol sinkron tidak merespons | Proses sinkronisasi sedang berjalan atau koneksi tidak aktif | Tunggu proses selesai dan periksa status koneksi |

---

## Panduan Terkait

- [Panduan Kunci API Terlingkup & Webhook](./user-guide-webhooks-api-keys.md) — webhook keluar dan kunci API terlingkup.
- [Panduan Order-to-Cash (O2C)](./user-guide-sales-o2c.md) — pesanan penjualan yang menjadi tujuan impor pesanan marketplace.
- [Panduan Produk](./user-guide-products.md) — master produk yang dipetakan ke ID produk/SKU eksternal.
- [Panduan Izin Akses](./user-guide-permissions.md) — pengelolaan izin `marketplace_connection` dan turunannya.
