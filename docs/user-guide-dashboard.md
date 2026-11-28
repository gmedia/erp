# Panduan: Dasbor

> **Disambiguasi dasbor:**
> - **Dasbor** (`/dashboard`) — ringkasan jumlah data master (pelanggan, karyawan, pemasok, aset). Panduan ini.
> - **Dasbor Keuangan** (`/financial-dashboard`) — KPI keuangan / YoY. Lihat `user-guide-financial-dashboard.md`.
> - **Dasbor Umur Piutang** (`/aging-dashboard`) — aging AR/AP. Lihat `user-guide-aging-dashboard.md`.
> - **Dasbor Aset** (`/asset-dashboard`) — distribusi & peringatan aset. Lihat `user-guide-asset-dashboard.md`.
> - **Dasbor Pipeline** (`/pipeline-dashboard`) — pemantauan pipeline. Lihat panduan pipeline.

## Gambaran Umum

Dasbor adalah halaman beranda aplikasi setelah masuk. Halaman ini menampilkan **empat kartu total** data master (bukan KPI keuangan). Data diambil dari `GET /api/dashboard` dan bersifat hanya baca.

Izin akses: `dashboard`.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Dasbor | `/dashboard` (root `/` mengarah ke sini) | Empat kartu total + pintasan operasional + campuran data master |

## 1. Mengakses Dasbor

1. Masuk dengan akun yang punya izin akses `dashboard`.
2. Klik **Dasbor** di bilah samping, atau buka `/dashboard`.
3. Tunggu data total termuat (angka tampil menggantikan `—` saat memuat).

## 2. Kartu Total

| Kartu | Arti |
|-------|------|
| Total Pelanggan | Jumlah pelanggan di sistem |
| Total Karyawan | Jumlah karyawan |
| Total Pemasok | Jumlah pemasok |
| Total Aset | Jumlah aset |

Angka diformat sesuai pengaturan regional aplikasi.

## 3. Panel Operasional

Di bawah kartu ada dua panel:

| Panel | Isi |
|-------|-----|
| Pintasan | Tautan langsung ke Persetujuan Saya, Pesanan Pembelian, dan Pemantauan Stok |
| Campuran data master | Bar relatif dari empat total yang sama (bukan KPI keuangan) |

Untuk KPI keuangan, gunakan **Dasbor Keuangan**.

## 4. Sumber Data & Galat

- API: `GET /api/dashboard` → `data.totals` (`customers`, `employees`, `suppliers`, `assets`).
- Jika permintaan gagal, kartu menampilkan `0` (nilai cadangan di frontend).

## FAQ

**Q: Kenapa tidak ada Pendapatan / Laba Bersih di Dasbor?**  
A: Itu ada di **Dasbor Keuangan** (`/financial-dashboard`), bukan di beranda.

**Q: Apakah saya bisa filter tahun fiskal di sini?**  
A: Tidak. Filter tahun fiskal ada di Dasbor Keuangan dan laporan keuangan.

**Q: Izin akses apa yang dibutuhkan?**  
A: `dashboard` untuk beranda; `financial_dashboard` untuk KPI keuangan.

## Lihat Juga

- `docs/user-guide-financial-dashboard.md`
- `docs/user-guide-aging-dashboard.md`
- `docs/user-guide-asset-dashboard.md`
