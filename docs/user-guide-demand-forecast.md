# Panduan: Peramalan Permintaan

Laporan **Peramalan Permintaan** membantu perencanaan stok dan pembelian dengan menghitung perkiraan kebutuhan barang per produk dan gudang secara deterministik dari riwayat penjualan. Tidak ada model AI yang dipakai: seluruh angka dihitung dari pergerakan stok keluar penjualan (`sales`) dengan aritmetika desimal yang konsisten.

## Membuka laporan

1. Buka menu **Peramalan Permintaan** di sidebar, atau kunjungi halaman `/reports/demand-forecast`.
2. Pilih filter yang diinginkan: gudang, cabang, kategori produk, atau cari nama/kode produk dan gudang.
3. Atur **Horizon** (30, 60, atau 90 hari) untuk menentukan panjang periode peramalan.
4. Atur **Jendela Histori** (90, 180, atau 365 hari) untuk menentukan rentang riwayat penjualan yang dirata-ratakan.
5. Aktifkan **Hanya perlu reorder** untuk menampilkan baris yang masih membutuhkan pemesanan ulang.

## Cara angka dihitung

- **Rata-rata permintaan harian** = total kuantitas penjualan keluar dalam jendela histori dibagi jumlah hari jendela tersebut.
- **Peramalan permintaan** = rata-rata permintaan harian × horizon hari. Bila produk memiliki minimal 12 bulan riwayat penjualan, indeks musiman sederhana untuk bulan berjalan diterapkan dan dibatasi pada rentang 0.50 sampai 2.00.
- **Stok tersedia** = saldo stok fisik terakhir di gudang dikurangi reservasi aktif yang belum kedaluwarsa.
- **Titik pemesanan ulang** diambil dari `min_qty` pada titik pemesanan ulang aktif untuk pasangan produk dan gudang tersebut (bernilai 0 bila belum diatur).
- **Saran jumlah reorder** = peramalan permintaan + titik pemesanan ulang − stok tersedia, minimal 0.
- **Keyakinan** bernilai *Riwayat Kurang* bila belum ada penjualan pada jendela histori; selain itu mengikuti banyaknya hari aktif penjualan (*Rendah*, *Sedang*, atau *Tinggi*).

## Memahami hasil

- Baris dengan **Saran Jumlah Reorder** lebih dari 0 perlu ditindaklanjuti melalui proses pengadaan atau pemesanan pembelian.
- Bila **Keyakinan** menunjukkan *Riwayat Kurang*, peramalan bernilai 0.00 dan sebaiknya gunakan titik pemesanan ulang atau keputusan manual.
- Data hanya mencakup perusahaan aktif dan cabang yang boleh diakses pengguna. Gudang milik perusahaan atau cabang lain akan ditolak.

## Membuat draf dokumen pengisian ulang

1. Pada tabel laporan, centang baris yang memiliki **Saran Jumlah Reorder** lebih dari 0.
2. Klik **Buat Dokumen Draf** di toolbar, lalu pilih target **Draf Permintaan Pembelian** atau **Draf RFQ**.
3. Sesuaikan jumlah, cabang, gudang, departemen, pemasok (untuk RFQ), tanggal kebutuhan, dan catatan bila perlu.
4. Setelah berhasil, gunakan tautan draf pada notifikasi untuk membuka dokumen. Dokumen selalu dibuat berstatus **draf** dan tidak otomatis disetujui atau diubah menjadi pesanan pembelian.
5. Baris yang dipilih harus berasal dari satu cabang; rujukan gudang, produk, dan pemasok di luar cabang/perusahaan aktif ditolak.

Untuk otomasi terjadwal, tersedia perintah CLI **opt-in** (tidak dijadwalkan otomatis) dengan kunci idempoten harian agar menjalankan ulang di hari yang sama tidak membuat draf ganda:

```bash
php artisan demand-forecast:generate-draft-replenishments \
  --company=1 --branch=1 --target=purchase_request --dry-run
```

Hapus `--dry-run` untuk benar-benar membuat draf. Opsi lain: `--warehouse=`, `--days=30|60|90`, dan `--min-qty=`.

## Mengekspor laporan

1. Terapkan filter yang diinginkan.
2. Klik tombol **Ekspor Excel** pada toolbar tabel. Berkas XLSX akan dibuat dengan filter yang sama seperti tampilan layar.
3. Endpoint ekspor juga menerima format CSV melalui parameter `format=csv`.

## Batasan dan tips

- Peramalan memakai pergerakan stok keluar bertipe `sales`; retur penjualan tidak mengurangi peramalan secara otomatis.
- Pastikan titik pemesanan ulang aktif sudah diisi untuk pasangan produk dan gudang yang ingin dipantau agar saran reorder lebih akurat.
- Gunakan jendela histori 365 hari bila ingin melihat pengaruh musiman tahunan.
