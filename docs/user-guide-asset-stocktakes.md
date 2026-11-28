# Panduan: Stock Opname Aset

## Gambaran Umum

Modul Stock Opname Aset mengelola proses stock opname (penghitungan fisik) aset perusahaan. Setiap stock opname mencatat referensi, cabang, tanggal rencana dan pelaksanaan, serta hasil pengecekan per aset. Stock opname yang sudah dilakukan menghasilkan laporan selisih untuk aset yang tidak ditemukan atau berada di lokasi yang salah.

Fitur utama:
- Perencanaan stock opname per cabang
- Proses "Lakukan" untuk mencatat hasil pengecekan per aset
- Pelacakan status (draf, sedang berjalan, selesai)
- Laporan selisih stock opname
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Stock Opname Aset | `/asset-stocktakes` | Daftar stock opname dengan filter, pencarian, CRUD |
| Lakukan Stock Opname Aset | `/asset-stocktakes/{ulid}/perform` | Halaman khusus untuk mencatat hasil pengecekan |
| Laporan Selisih Stock Opname Aset | `/reports/asset-stocktake-variances` | Laporan selisih hasil stock opname |

## 1. Daftar Stock Opname Aset

Halaman `/asset-stocktakes` menampilkan tabel stock opname:

**Kolom tabel:**
- Reference: Nomor referensi stock opname (dibuat otomatis)
- Branch: Cabang yang di-stock opname
- Planned Date: Tanggal rencana pelaksanaan
- Performed Date: Tanggal pelaksanaan aktual
- Status: draf, sedang berjalan, selesai
- Created By: Pengguna yang membuat

**Filter tersedia:**
- Pencarian: berdasarkan referensi atau catatan
- Branch: pemilih asinkron
- Status: daftar pilihan (draf/sedang berjalan/selesai)

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Stock Opname Baru

Klik tombol **Tambah** untuk membuka formulir stock opname.

**Kolom formulir:**
- Branch: pilih cabang yang akan di-stock opname (wajib)
- Planned Date: tanggal rencana pelaksanaan (wajib)
- Notes: catatan atau instruksi (opsional)

Klik **Simpan**. Stock opname dibuat dengan status **Draf**.

## 3. Melakukan Stock Opname

Setelah stock opname dibuat, proses pengecekan dilakukan di halaman khusus:

1. Buka daftar stock opname
2. Klik tombol **Lakukan** pada stock opname yang ingin dijalankan
3. Anda akan diarahkan ke halaman `/asset-stocktakes/{ulid}/perform`
4. Halaman ini menampilkan daftar aset di cabang tersebut dengan kolom:
   - **Kode Aset** dan **Nama Aset**: Identitas aset
   - **Lokasi Seharusnya**: Lokasi seharusnya menurut sistem
   - **Lokasi Ditemukan**: Lokasi aktual ditemukan (isi manual)
   - **Hasil**: ditemukan, tidak ditemukan, rusak, dipindahkan
   - **Catatan**: Catatan pengecekan
   - **Diperiksa Oleh**: Nama petugas pengecekan
   - **Diperiksa Pada**: Waktu pengecekan

5. Untuk setiap aset, isi **Lokasi Ditemukan** dan **Hasil**
6. Klik **Simpan** untuk menyimpan kemajuan

## 4. Menyelesaikan Stock Opname

Setelah semua aset selesai dicek:

1. Klik tombol **Selesaikan**
2. Status berubah menjadi **Selesai**
3. Tanggal Pelaksanaan terisi otomatis
4. Laporan selisih tersedia di Laporan Selisih Stock Opname Aset

## 5. Alur Status

| Status | Keterangan |
|--------|------------|
| Draf | Stock opname direncanakan, belum dimulai |
| Sedang Berjalan | Stock opname sedang berjalan, pengecekan dapat dilakukan bertahap |
| Selesai | Stock opname selesai, laporan selisih tersedia |

## 6. Laporan Selisih

Hasil stock opname yang sudah selesai dapat dilihat di **Laporan Selisih Stock Opname Aset** (`/reports/asset-stocktake-variances`). Laporan ini menampilkan aset yang:
- **Tidak Ditemukan**: Aset tidak ditemukan di lokasi manapun
- **Dipindahkan**: Aset ditemukan di lokasi yang berbeda dari lokasi seharusnya
- **Rusak**: Aset ditemukan dalam kondisi rusak

## 7. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data stock opname ke Excel.

## FAQ

**Q: Apakah stock opname yang sudah selesai bisa diubah?**
A: Tidak. Stock opname yang sudah selesai bersifat final.

**Q: Apakah bisa melakukan stock opname sebagian?**
A: Ya. Anda bisa menyimpan kemajuan di halaman Lakukan dan melanjutkan nanti. Status tetap Sedang Berjalan sampai semua aset dicek.

**Q: Apa perbedaan Stock Opname Aset dengan Stock Opname Persediaan?**
A: Stock Opname Aset untuk aset tetap (fixed assets), sedangkan Stock Opname Persediaan untuk stok persediaan (inventory).
