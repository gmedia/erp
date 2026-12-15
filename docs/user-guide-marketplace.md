# Panduan: Marketplace

## Gambaran Umum

Modul Marketplace menghubungkan ERP dengan penyedia marketplace eksternal (Shopee, Tokopedia, Lazada, TikTok Shop, atau penyedia lain) melalui koneksi per perusahaan. Setiap koneksi menyimpan kredensial API dan rahasia webhook secara terenkripsi, memetakan produk ERP ke ID produk/SKU eksternal, dan mencatat jejak sinkronisasi stok, harga, serta pesanan.

Integrasi penyedia bersifat opsional: adapter marketplace dipasang sebagai paket atau konfigurasi terpisah. Tanpa adapter, koneksi tetap dapat dikelola dan diuji, tetapi sinkronisasi akan melaporkan bahwa penyedia belum didukung.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Koneksi Marketplace | `/marketplace/connections` | Daftar, tambah, ubah, uji, dan hapus koneksi marketplace |
| Detail Koneksi | `/marketplace/connections/{ulid}` | Pemetaan produk, log sinkronisasi, dan pemicu sinkronisasi manual |

Menu Marketplace tampil bila pengguna memiliki izin `marketplace_connection`. Tombol aksi mengikuti izin turunan: `marketplace_connection.create`, `marketplace_connection.edit`, `marketplace_connection.delete`, dan `marketplace_connection.sync`.

---

## Koneksi Marketplace

Halaman **Koneksi Marketplace** menampilkan daftar koneksi dengan kolom nama, penyedia, status aktif, waktu sinkronisasi terakhir, dan aksi. Gunakan pencarian serta filter penyedia/status untuk mempersempit daftar.

### Menambah dan Mengubah Koneksi

1. Buka **Koneksi Marketplace** (`/marketplace/connections`).
2. Klik **Tambah Koneksi**.
3. Pilih **Penyedia**, isi **Nama Koneksi**, dan opsional pilih **Cabang**.
4. Isi **Kredensial API** sesuai penyedia (mis. Partner ID/Partner Key/Shop ID untuk Shopee, Client ID/Client Secret untuk Tokopedia, App Key/App Secret/Access Token untuk Lazada).
5. Isi **Webhook Secret** bila webhook penyedia diaktifkan.
6. Atur **Pengaturan Sinkronisasi** (stok, harga, pesanan) dan toggle **Aktif**.
7. Klik **Simpan**.

Kredensial dan webhook secret bersifat write-only: nilainya tidak pernah ditampilkan kembali setelah disimpan. Saat mengubah koneksi, biarkan field kredensial kosong untuk mempertahankan nilai yang tersimpan.

### Menguji Koneksi

Buka menu aksi koneksi lalu pilih **Uji Koneksi**, atau gunakan tombol **Uji Koneksi** pada dialog ubah. Hasil uji ditampilkan sebagai notifikasi berhasil atau gagal.

### Menghapus Koneksi

Pilih **Hapus** pada menu aksi koneksi, lalu konfirmasi. Penghapusan koneksi juga menghapus pemetaan produk dan log sinkronisasinya.

---

## Pemetaan Produk

Halaman detail koneksi memiliki tab **Pemetaan Produk** untuk menghubungkan produk ERP dengan ID produk/SKU eksternal pada koneksi tersebut.

1. Klik **Tambah Pemetaan**.
2. Pilih **Produk** ERP melalui pencarian.
3. Isi **ID Produk Eksternal** (wajib unik per koneksi) dan opsional **SKU Eksternal**.
4. Atur toggle **Aktif** lalu klik **Simpan**.
5. Gunakan menu aksi baris untuk **Ubah** atau **Hapus** pemetaan.

Produk yang dipetakan harus berasal dari perusahaan yang sama dengan koneksi.

---

## Log Sinkronisasi dan Pemicu Manual

Tab **Log Sinkronisasi** menampilkan riwayat sinkronisasi masuk/keluar untuk koneksi, lengkap dengan filter arah (masuk/keluar), status (menunggu/berhasil/gagal), jenis entitas (pesanan/stok/harga), serta paginasi.

Tombol **Sinkron Stok**, **Sinkron Harga**, dan **Sinkron Pesanan** pada header detail memicu sinkronisasi manual. Hasilnya ditampilkan sebagai ringkasan notifikasi (jumlah berhasil/gagal untuk stok dan harga, jumlah ditarik/diimpor untuk pesanan), dan log baru langsung muncul di tab **Log Sinkronisasi**.
