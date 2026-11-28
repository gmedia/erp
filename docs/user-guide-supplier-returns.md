# Panduan: Retur Pemasok

## Gambaran Umum

Modul Retur Pemasok mencatat pengembalian barang ke pemasok. Retur dapat dilakukan berdasarkan Pesanan Pembelian (PO) atau Penerimaan Barang (GR) yang sudah dikonfirmasi. Setiap retur mencatat alasan pengembalian, kuantitas, dan dampaknya terhadap stok gudang.

Fitur utama:
- Pencatatan retur berdasarkan PO atau GR
- Berbagai alasan retur (rusak, tidak sesuai, kedaluwarsa, dll)
- Otomatis mengurangi stok gudang
- Pelacakan status retur
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Retur Pemasok | `/supplier-returns` | Daftar retur dengan filter, pencarian, CRUD, ekspor |
| Pesanan Pembelian | `/purchase-orders` | PO sumber retur |
| Penerimaan Barang | `/goods-receipts` | GR sumber retur |

## 1. Daftar Retur Pemasok

Halaman `/supplier-returns` menampilkan tabel retur:

**Kolom tabel:**
- Return Number: Nomor retur (dibuat otomatis)
- PO Number: Nomor PO terkait
- GR Number: Nomor GR terkait
- Supplier: Nama pemasok
- Warehouse: Gudang asal retur
- Return Date: Tanggal retur
- Reason: Alasan retur
- Status: draf, dikonfirmasi, dibatalkan

**Filter tersedia:**
- Pencarian: berdasarkan nomor retur atau catatan
- Supplier: pemilih asinkron
- Warehouse: pemilih asinkron
- Status: daftar pilihan status

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Retur Pemasok Baru

Klik tombol **Tambah** untuk membuka formulir retur.

**Kolom formulir bagian utama:**
- Purchase Order: pilih PO (wajib)
- Goods Receipt: pilih GR (opsional, filter berdasarkan PO)
- Supplier: terisi otomatis dari PO
- Warehouse: gudang asal (terisi otomatis)
- Return Date: tanggal retur (wajib)
- Reason: alasan retur (wajib)
- Notes: catatan tambahan (opsional)

### Item Retur

Setelah PO dipilih, item yang sudah diterima akan muncul. Untuk setiap item:

- Product: nama produk (hanya baca)
- Received Qty: jumlah yang sudah diterima (hanya baca)
- Return Qty: jumlah yang diretur (isi manual)
- Unit Price: harga satuan (hanya baca)
- Reason: alasan retur per item (opsional)

Klik **Simpan**. Retur dibuat dengan status **Draf**.

## 3. Konfirmasi Retur

Klik tombol **Konfirmasi** untuk mengonfirmasi retur. Sistem akan mengurangi stok gudang sesuai kuantitas retur dan membuat jurnal retur.

## 4. Membatalkan Retur yang Sudah Dikonfirmasi

Retur yang sudah **dikonfirmasi** dapat dibatalkan dari halaman rincian (tombol **Batalkan**). Sistem akan menampilkan dialog konfirmasi berisi alasan pembatalan; isi alasan lalu konfirmasi.

Saat dibatalkan:
- Stok gudang dikembalikan lewat mutasi pembalik. Riwayat mutasi asli tidak dihapus.
- Jurnal retur dibalik dengan jurnal pembalik yang mencerminkan baris jurnal asli (akun dan nilai dibalik). Tanggal jurnal dan tanggal mutasi pembalik adalah tanggal pembatalan.
- Status retur menjadi **Dibatalkan**.
- Pembatalan ditolak jika periode fiskal tanggal pembatalan sudah ditutup. Retur yang sudah dibatalkan tidak bisa dibatalkan lagi.

Pembatalan hanya tersedia untuk pengguna yang memiliki izin akses ubah retur pemasok.

## 5. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data retur ke Excel.

## FAQ

**Q: Apakah retur yang sudah dikonfirmasi bisa diubah?**
A: Tidak. Retur yang sudah dikonfirmasi tidak bisa diubah. Jika keliru, batalkan retur (lihat bagian 4) lalu buat retur baru.

**Q: Apakah retur yang sudah dikonfirmasi bisa dibatalkan?**
A: Bisa, lewat aksi Batalkan dengan alasan. Stok dan jurnal dibalik otomatis, dan tanggal pembatalan dipakai sebagai tanggal pembalik.

**Q: Apakah retur bisa dilakukan tanpa GR?**
A: Ya, retur bisa langsung dari PO tanpa melalui GR.

**Q: Apa yang terjadi pada stok setelah retur dikonfirmasi?**
A: Stok di gudang akan berkurang sesuai kuantitas retur yang dikonfirmasi.
