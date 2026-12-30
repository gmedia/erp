# Panduan: Pesanan Pembelian

## Gambaran Umum

Modul Pesanan Pembelian (PO) digunakan untuk membuat pesanan pembelian resmi ke pemasok. PO dapat dibuat secara manual atau dikonversi dari Permintaan Pembelian (PR) yang sudah disetujui. PO mencatat rincian item yang dipesan, harga, jadwal pengiriman, dan menjadi dasar untuk penerimaan barang.

Fitur utama:
- Pembuatan PO manual atau konversi dari PR
- Rincian item dengan kuantitas, harga, dan diskon
- Pelacakan status dari draf hingga diterima
- Integrasi dengan Penerimaan Barang dan Retur Pemasok
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Pesanan Pembelian | `/purchase-orders` | Daftar PO dengan filter, pencarian, CRUD, ekspor |
| Permintaan Pembelian | `/purchase-requests` | Sumber PR untuk konversi ke PO |
| Penerimaan Barang | `/goods-receipts` | Penerimaan barang dari PO |
| Retur Pemasok | `/supplier-returns` | Retur barang ke pemasok |

## 1. Daftar Pesanan Pembelian

Halaman `/purchase-orders` menampilkan tabel PO:

**Kolom tabel:**
- PO Number: Nomor PO (dibuat otomatis, format: PO-XXXXX)
- Supplier: Nama pemasok
- Warehouse: Gudang tujuan
- Order Date: Tanggal pemesanan
- Expected Delivery: Tanggal perkiraan tiba
- Status: draf, diajukan, disetujui, dipesan, diterima sebagian, diterima, dibatalkan
- Grand Total: Total nilai PO

**Filter tersedia:**
- Pencarian: berdasarkan nomor PO, syarat pembayaran, catatan, atau alamat pengiriman
- Supplier: pemilih asinkron
- Warehouse: pemilih asinkron
- Status: daftar pilihan status

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Pesanan Pembelian Baru

Klik tombol **Tambah** untuk membuka formulir PO.

**Kolom formulir bagian utama:**
- Supplier: pilih pemasok (wajib)
- Warehouse: pilih gudang tujuan (wajib)
- Order Date: tanggal pemesanan (wajib)
- Expected Delivery: tanggal perkiraan tiba (wajib)
- Payment Terms: syarat pembayaran (opsional)
- Shipping Address: alamat pengiriman (opsional)
- Notes: catatan tambahan (opsional)

### Menambahkan Item PO

Klik **Tambah Item** untuk menambahkan produk yang dipesan:

- Product: pilih produk (wajib)
- Unit: satuan stok produk terisi otomatis; pilih satuan tambahan seperti dus bila terdaftar di data produk
- Quantity: jumlah dipesan (wajib)
- Unit Price: harga satuan (wajib)
- Discount (%): diskon dalam persen (opsional)
- Tax (%): pajak dalam persen (opsional)
- Notes: catatan per item (opsional)

Grand Total dihitung dari subtotal semua item setelah diskon dan pajak.

Klik **Simpan**. PO dibuat dengan status **Draf**.

## 3. Konversi dari Permintaan Pembelian

PO dapat dibuat otomatis dari PR yang sudah disetujui:

1. Buka PR yang berstatus **Disetujui**
2. Klik tombol **Konversi ke PO**
3. Formulir PO akan terisi otomatis dengan data dari PR
4. Sesuaikan jika diperlukan, lalu klik **Simpan**

## 4. Alur Status PO

| Status | Keterangan |
|--------|------------|
| Draf | PO baru dibuat |
| Diajukan | PO diajukan untuk persetujuan |
| Disetujui | PO disetujui, siap dikirim ke pemasok |
| Dipesan | PO sudah dikirim ke pemasok |
| Diterima Sebagian | Sebagian barang sudah diterima |
| Diterima | Semua barang sudah diterima |
| Dibatalkan | PO dibatalkan |

## 5. Penerimaan Barang

Barang yang diterima dari PO dicatat di modul Penerimaan Barang. GR akan otomatis memperbarui status PO:
- Jika sebagian diterima → Diterima Sebagian
- Jika semua diterima → Diterima

## 6. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data PO ke Excel.

## 7. Unduh PDF dan Cetak

Buka detail PO lewat aksi **Lihat**, lalu pilih:

- **Unduh PDF** untuk menyimpan PO sebagai berkas PDF bernama sesuai nomor PO.
- **Cetak** untuk membuka PDF di tab baru, lalu cetak dari penampil PDF browser. Izinkan pop-up bila browser memblokirnya.

- Kop dokumen memakai nama, logo, dan NPWP perusahaan penerbit. Bila logo belum diunggah, tampil inisial perusahaan.
- Alamat, telepon, dan email di **Pengaturan** hanya dipakai untuk perusahaan default. Perusahaan lain memakai alamat pajak cabangnya.
- Bahasa dokumen mengikuti bahasa tampilan Anda saat itu.

## 8. Kirim PO lewat Email

Klik **Kirim Email** di detail PO untuk mengirim PDF-nya ke pemasok. Tombol ini membutuhkan izin `purchase_order.edit`. Penerima terisi
dari email pemasok bila ada; **CC**, **Subjek**, dan **Pesan** opsional.

- Status PO tidak berubah setelah email terkirim.
- Penerima dan nomor dokumen dicatat di **Audit Log**. Batasnya 10 email per menit untuk setiap pengguna.
- Bila email keluar belum diatur, minta administrator mengisi SMTP di **Pengaturan**.

## FAQ

**Q: Apakah PO yang sudah diterima masih bisa diubah?**
A: Tidak. PO dengan status diterima atau diterima sebagian tidak dapat diubah.

**Q: Bagaimana jika barang yang diterima tidak sesuai?**
A: Gunakan modul Retur Pemasok untuk mencatat retur barang ke pemasok.

**Q: Apakah bisa membuat PO tanpa PR?**
A: Ya, PO bisa dibuat langsung tanpa melalui PR.
