# Panduan: Penerimaan Barang

## Gambaran Umum

Modul Penerimaan Barang (GR) mencatat penerimaan barang dari pemasok berdasarkan Pesanan Pembelian (PO). Setiap GR mencatat kuantitas yang diterima, diterima sebagian, atau ditolak, dan otomatis memperbarui status PO terkait.

Fitur utama:
- Penerimaan barang berdasarkan PO
- Pencatatan kuantitas diterima vs ditolak
- Surat Jalan Pemasok untuk referensi
- Otomatis memperbarui status PO
- Integrasi dengan Retur Pemasok untuk retur
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Penerimaan Barang | `/goods-receipts` | Daftar GR dengan filter, pencarian, CRUD, ekspor |
| Pesanan Pembelian | `/purchase-orders` | PO sumber penerimaan barang |
| Retur Pemasok | `/supplier-returns` | Retur barang yang sudah diterima |

## 1. Daftar Penerimaan Barang

Halaman `/goods-receipts` menampilkan tabel GR:

**Kolom tabel:**
- GR Number: Nomor GR (dibuat otomatis)
- PO Number: Nomor PO terkait
- Warehouse: Gudang penerima
- Receipt Date: Tanggal penerimaan
- Supplier Delivery Note: Nomor surat jalan pemasok
- Status: draf, dikonfirmasi, dibatalkan

**Filter tersedia:**
- Pencarian: berdasarkan nomor GR, surat jalan pemasok, atau catatan
- Warehouse: pemilih asinkron
- Status: daftar pilihan status
- PO Number: pemilih asinkron

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Penerimaan Barang Baru

Klik tombol **Tambah** untuk membuka formulir GR.

**Kolom formulir bagian utama:**
- Purchase Order: pilih PO yang barangnya diterima (wajib)
- Warehouse: gudang penerima (terisi otomatis dari PO)
- Receipt Date: tanggal penerimaan (wajib)
- Supplier Delivery Note: nomor surat jalan pemasok (opsional)
- Notes: catatan tambahan (opsional)

### Item Penerimaan

Setelah PO dipilih, item akan otomatis terisi dari PO. Untuk setiap item:

- Product: nama produk (hanya baca)
- Ordered Qty: jumlah dipesan (hanya baca)
- Received Qty: jumlah diterima (isi manual)
- Accepted Qty: jumlah diterima kondisi baik
- Rejected Qty: jumlah ditolak
- Notes: catatan per item (opsional)

Klik **Simpan**. GR dibuat dengan status **Draf**.

## 3. Konfirmasi GR

Setelah GR disimpan, klik tombol **Konfirmasi** untuk mengonfirmasi penerimaan. Sistem akan:
- Memperbarui stok di gudang sesuai Accepted Qty
- Memperbarui status PO (diterima sebagian atau diterima)
- Mencatat jumlah ditolak untuk ditindaklanjuti

## 4. Melihat Rincian GR

Klik ikon **Lihat** untuk melihat rincian GR termasuk item yang diterima dan ditolak.

## 5. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data GR ke Excel.

## FAQ

**Q: Apakah GR yang sudah dikonfirmasi bisa diubah?**
A: Tidak. GR yang sudah dikonfirmasi bersifat final.

**Q: Bagaimana jika ada barang yang ditolak?**
A: Barang yang ditolak dicatat di GR. Jika perlu retur ke pemasok, gunakan modul Retur Pemasok.

**Q: Bisakah satu GR untuk beberapa PO?**
A: Tidak. Satu GR hanya untuk satu PO. Buat GR terpisah untuk setiap PO.
