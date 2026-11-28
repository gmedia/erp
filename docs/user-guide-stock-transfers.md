# Panduan: Transfer Stok

## Gambaran Umum

Modul Transfer Stok mencatat pemindahan stok barang antar gudang. Setiap transfer mencatat gudang asal, gudang tujuan, item yang dipindahkan, dan tanggal estimasi tiba. Transfer yang sudah dikonfirmasi akan mengurangi stok di gudang asal dan menambah stok di gudang tujuan.

Fitur utama:
- Pemindahan stok antar gudang
- Pelacakan status dari draf hingga diterima
- Tanggal transfer dan estimasi tiba
- Soft-cancel (status dibatalkan, bukan hapus)
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Transfer Stok | `/stock-transfers` | Daftar transfer dengan filter, pencarian, CRUD, ekspor |
| Mutasi Stok | `/stock-movements` | Kartu stok yang mencatat semua pergerakan |
| Pemantauan Stok | `/stock-monitor` | Dasbor pemantauan stok per gudang |

## 1. Daftar Transfer Stok

Halaman `/stock-transfers` menampilkan tabel transfer:

**Kolom tabel:**
- Transfer Number: Nomor transfer (dibuat otomatis)
- From Warehouse: Gudang asal
- To Warehouse: Gudang tujuan
- Transfer Date: Tanggal transfer
- Expected Arrival: Estimasi tanggal tiba
- Status: draf, dalam perjalanan, diterima, dibatalkan

**Filter tersedia:**
- Pencarian: berdasarkan nomor transfer atau catatan
- From Warehouse: pemilih asinkron
- To Warehouse: pemilih asinkron
- Status: daftar pilihan status

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Transfer Stok Baru

Klik tombol **Tambah** untuk membuka formulir transfer.

**Kolom formulir bagian utama:**
- From Warehouse: pilih gudang asal (wajib)
- To Warehouse: pilih gudang tujuan (wajib, harus berbeda)
- Transfer Date: tanggal transfer (wajib)
- Expected Arrival: estimasi tanggal tiba (wajib)
- Notes: catatan tambahan (opsional)

### Menambahkan Item Transfer

Klik **Tambah Item** untuk menambahkan produk yang dipindahkan:

- Product: pilih produk (wajib, hanya produk yang ada di gudang asal)
- Unit: satuan produk (terisi otomatis)
- Available Qty: stok tersedia di gudang asal (hanya baca)
- Transfer Qty: jumlah yang dipindahkan (wajib, maksimal kuantitas tersedia)
- Notes: catatan per item (opsional)

Klik **Simpan**. Transfer dibuat dengan status **Draf**.

## 3. Alur Transfer

| Status | Keterangan |
|--------|------------|
| Draf | Transfer baru dibuat, belum diproses |
| Dalam Perjalanan | Barang sedang dalam perjalanan |
| Diterima | Barang sudah diterima di gudang tujuan |
| Dibatalkan | Transfer dibatalkan (soft-cancel) |

## 4. Menerima Barang di Gudang Tujuan

Setelah transfer berstatus **Dalam Perjalanan**, barang dapat diterima di gudang tujuan:
1. Buka rincian transfer
2. Klik tombol **Terima**
3. Stok di gudang asal berkurang, stok di gudang tujuan bertambah

### Nilai Persediaan Saat Transfer

- Saat transfer dikirim (Dalam Perjalanan), nilai barang dipindahkan dari akun **Persediaan** gudang asal ke akun **Persediaan dalam Perjalanan**. Nilainya = kuantitas kirim x average cost gudang asal.
- Saat transfer diterima, nilai dipindahkan dari **Persediaan dalam Perjalanan** ke **Persediaan** gudang tujuan. Nilainya = kuantitas terima x biaya kirim.
- Gudang tujuan menghitung average cost barunya dengan biaya kirim tersebut.
- Jika kuantitas terima lebih kecil dari kuantitas kirim, selisih kurang dicatat sebagai **Beban Selisih Persediaan** (kuantitas kirim - kuantitas terima) x biaya kirim.
- Transfer yang dibatalkan sebelum diterima dijurnal pembalik, sehingga saldo **Persediaan dalam Perjalanan** kembali nol untuk transfer tersebut.
- Akun Persediaan dalam Perjalanan diatur di **Pengaturan Admin > Akuntansi**. Akun bawaan tersedia di bagan akun (CoA) seed.
- Saldo barang dalam perjalanan ditampilkan di Pemantauan Stok dan laporan valuasi persediaan.

## 5. Membatalkan Transfer

Klik ikon **Hapus** pada transfer berstatus **Draf**. Sistem akan mengubah status menjadi **Dibatalkan** (soft-cancel).

## 6. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data transfer ke Excel.

## FAQ

**Q: Apakah transfer bisa antar gudang yang sama?**
A: Tidak. Gudang Asal dan Gudang Tujuan harus berbeda.

**Q: Apakah bisa transfer melebihi stok yang tersedia?**
A: Tidak. Kuantitas Transfer maksimal sesuai Kuantitas Tersedia di gudang asal.

**Q: Apakah transfer yang sudah diterima bisa dibatalkan?**
A: Tidak. Transfer dengan status diterima tidak dapat dibatalkan. Gunakan transfer baru untuk mengembalikan stok.
