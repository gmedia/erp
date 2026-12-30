# Panduan: Permintaan Pembelian

## Gambaran Umum

Modul Permintaan Pembelian (PR) digunakan untuk mengajukan permintaan pembelian barang atau jasa dari departemen internal. Setiap PR dapat berisi beberapa item dengan spesifikasi kuantitas, estimasi harga, dan prioritas. PR yang disetujui dapat dikonversi menjadi Pesanan Pembelian (PO).

Fitur utama:
- Pengajuan permintaan pembelian dengan rincian item
- Prioritas permintaan (rendah, sedang, tinggi, mendesak)
- Alur persetujuan sebelum konversi ke PO
- Pelacakan status dari draf hingga disetujui/ditolak/dikonversi
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Permintaan Pembelian | `/purchase-requests` | Daftar PR dengan filter, pencarian, CRUD, ekspor |
| Pesanan Pembelian | `/purchase-orders` | Daftar PO yang dapat dibuat dari PR yang disetujui |

**Cabang:** Pengguna yang tercatat di satu cabang hanya melihat PR cabangnya, dan PR barunya selalu masuk ke cabang itu. Pemohon tetap bisa dipilih dari cabang lain. Pemegang izin `view_all_branches` dan pengguna tanpa cabang melihat semua cabang di perusahaannya.

## 1. Daftar Permintaan Pembelian

Halaman `/purchase-requests` menampilkan tabel PR dengan fitur:

**Kolom tabel:**
- PR Number: Nomor PR (dibuat otomatis)
- Branch: Cabang pemohon
- Department: Departemen pemohon
- Requester: Nama pemohon
- Request Date: Tanggal pengajuan
- Required Date: Tanggal dibutuhkan
- Priority: rendah, sedang, tinggi, mendesak
- Status: draf, diajukan, disetujui, ditolak, dikonversi
- Estimated Amount: Estimasi total nilai

**Filter tersedia:**
- Pencarian: berdasarkan nomor PR, catatan, atau alasan penolakan
- Branch: pemilih asinkron
- Department: pemilih asinkron
- Status: daftar pilihan (draf/diajukan/disetujui/ditolak/dikonversi)
- Priority: daftar pilihan (rendah/sedang/tinggi/mendesak)

**Pengurutan:** Semua kolom dapat diurutkan. Klik judul kolom untuk mengurutkan menaik/menurun.

## 2. Membuat Permintaan Pembelian Baru

Klik tombol **Tambah** di bilah alat untuk membuka formulir PR baru.

**Kolom formulir bagian utama:**
- Branch: pilih cabang (wajib)
- Department: pilih departemen (wajib)
- Requester: pilih karyawan pemohon (wajib)
- Request Date: tanggal pengajuan (bawaan hari ini)
- Required Date: tanggal dibutuhkan (wajib)
- Priority: pilih prioritas (wajib, bawaan: sedang)
- Notes: catatan tambahan (opsional)

### Menambahkan Item PR

Klik **Tambah Item** untuk menambahkan barang/jasa yang diminta:

- Product: pilih produk (wajib)
- Unit: satuan stok produk terisi otomatis; pilih satuan tambahan seperti dus bila terdaftar di data produk
- Quantity: jumlah yang diminta (wajib)
- Estimated Unit Price: estimasi harga satuan (opsional)
- Notes: catatan per item (opsional)

Estimated Amount total dihitung dari jumlah item.

Klik **Simpan** untuk menyimpan. PR dibuat dengan status **Draf**.

## 3. Melihat dan Mengubah PR

Klik ikon **Lihat** (mata) pada kolom Aksi untuk melihat rincian PR.
Klik ikon **Ubah** (pensil) untuk mengubah PR yang masih berstatus draf.

## 4. Alur Status PR

| Status | Keterangan | Aksi Berikutnya |
|--------|------------|-----------------|
| Draf | PR baru dibuat, belum diajukan | Ubah, Kirim, Hapus |
| Diajukan | PR diajukan untuk persetujuan | Setujui, Tolak |
| Disetujui | PR disetujui, siap konversi ke PO | Konversi ke PO |
| Ditolak | PR ditolak | Lihat alasan penolakan |
| Dikonversi | PR sudah dikonversi menjadi PO | Lihat PO terkait |

## 5. Menghapus PR

Klik ikon **Hapus** (tempat sampah) pada PR berstatus **Draf**. PR dengan status selain draf tidak dapat dihapus.

## 6. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data PR ke Excel. Filter yang aktif akan diterapkan ke hasil ekspor.

## FAQ

**Q: Bagaimana cara mengonversi PR ke PO?**
A: Setelah PR berstatus Disetujui, buka rincian PR dan klik tombol "Konversi ke PO". Sistem akan membuka formulir PO baru dengan data dari PR.

**Q: Apakah PR yang sudah dikonversi masih bisa diubah?**
A: Tidak. PR yang sudah dikonversi (status: dikonversi) bersifat hanya baca.

**Q: Siapa yang bisa menyetujui PR?**
A: Persetujuan mengikuti alur persetujuan yang dikonfigurasi di modul Alur Persetujuan untuk tipe PurchaseRequest.
