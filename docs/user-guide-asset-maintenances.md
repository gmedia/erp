# Panduan: Pemeliharaan Aset

## Gambaran Umum

Modul Pemeliharaan Aset mencatat jadwal dan riwayat perawatan aset perusahaan. Setiap perawatan memiliki tipe (preventif, korektif, kalibrasi, lainnya), status, jadwal, dan biaya. Terintegrasi dengan modul Aset dan Pemasok untuk pelacakan perawatan lengkap.

Fitur utama:
- Penjadwalan perawatan preventif dan korektif
- Pelacakan status perawatan (dijadwalkan, sedang berjalan, selesai, dibatalkan)
- Pencatatan biaya perawatan dan pemasok
- Integrasi dengan data aset (nama, kode, lokasi)
- Ekspor data ke Excel

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Pemeliharaan Aset | `/asset-maintenances` | Daftar perawatan dengan filter, pencarian, CRUD, ekspor |
| Aset | `/assets` | Data aset dan profil aset |
| Dasbor Aset | `/asset-dashboard` | Dasbor aset termasuk peringatan pemeliharaan |

## 1. Daftar Pemeliharaan Aset

Halaman `/asset-maintenances` menampilkan tabel perawatan:

**Kolom tabel:**
- Asset: Nama dan kode aset
- Type: preventif, korektif, kalibrasi, lainnya
- Status: dijadwalkan, sedang berjalan, selesai, dibatalkan
- Scheduled: Tanggal jadwal perawatan
- Performed: Tanggal pelaksanaan
- Supplier: Pemasok pelaksana
- Notes: Catatan perawatan
- Cost: Biaya perawatan

**Filter tersedia:**
- Pencarian: berdasarkan kode, nama, atau catatan
- Asset: pemilih asinkron
- Type: daftar pilihan (preventif/korektif/kalibrasi/lainnya)
- Status: daftar pilihan (dijadwalkan/sedang berjalan/selesai/dibatalkan)
- Supplier: pemilih asinkron

**Pengurutan:** Semua kolom dapat diurutkan.

## 2. Membuat Perawatan Baru

Klik tombol **Tambah** untuk membuka formulir perawatan.

**Kolom formulir:**
- Asset: pilih aset yang dirawat (wajib)
- Maintenance Type: pilih tipe perawatan (wajib)
  - **Preventif**: Perawatan rutin terjadwal
  - **Korektif**: Perbaikan karena kerusakan
  - **Kalibrasi**: Kalibrasi alat
  - **Lainnya**: Jenis perawatan lainnya
- Status: default "dijadwalkan"
- Scheduled Date: tanggal jadwal perawatan (wajib)
- Performed Date: tanggal pelaksanaan (opsional, diisi saat selesai)
- Supplier: pemasok pelaksana (opsional)
- Cost: biaya perawatan (opsional)
- Notes: catatan atau deskripsi pekerjaan (opsional)

Klik **Simpan**. Perawatan dibuat dengan status **Dijadwalkan**.

## 3. Alur Kerja Perawatan

| Status | Keterangan |
|--------|------------|
| Dijadwalkan | Perawatan dijadwalkan, belum dimulai |
| Sedang Berjalan | Perawatan sedang berlangsung |
| Selesai | Perawatan selesai, isi tanggal pelaksanaan |
| Dibatalkan | Perawatan dibatalkan |

## 4. Menyelesaikan Perawatan

1. Buka rincian perawatan
2. Klik **Ubah**
3. Ubah status menjadi **Selesai**
4. Isi **Tanggal Pelaksanaan** dan **Biaya** (jika ada)
5. Klik **Simpan**

## 5. Ekspor Data

Klik tombol **Ekspor** untuk mengunduh data perawatan ke Excel.

## FAQ

**Q: Apakah bisa menjadwalkan perawatan berulang?**
A: Saat ini perawatan dibuat per kejadian. Untuk perawatan rutin, buat jadwal baru setiap periode.

**Q: Apakah biaya perawatan mempengaruhi nilai aset?**
A: Biaya perawatan dicatat terpisah dan tidak otomatis mempengaruhi nilai buku aset.

**Q: Di mana melihat riwayat perawatan sebuah aset?**
A: Buka Profil Aset di `/assets/{ulid}`, tab "Pemeliharaan" menampilkan semua riwayat perawatan aset tersebut.
