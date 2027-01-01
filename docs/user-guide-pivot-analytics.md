# Panduan: Analitik Pivot

> Panduan ini mencakup halaman **Analitik Pivot** (`/reports/pivot-analytics`) dan dialog
> **Atur Widget Dasbor** untuk menyimpan preferensi tampilan widget per pengguna.

## Gambaran Umum

Halaman **Analitik Pivot** menampilkan matriks pivot deterministik dan read-only dari tiga dataset
yang diizinkan: **Faktur Penjualan**, **Tagihan Pembelian**, dan **Baris Jurnal**. Seluruh angka
dihitung di server dengan BCMath (tanpa pembulatan float), dibatasi pada perusahaan aktif dan
cabang yang boleh diakses pengguna, serta hanya memuat dokumen berstatus posted/terkonfirmasi
sesuai konvensi laporan.

Hasil pivot disajikan sebagai tabel matriks (baris x kolom) lengkap dengan total baris, total
kolom, dan total keseluruhan. Halaman yang sama menyediakan tampilan grafik batang, batang
bertumpuk, atau garis, serta ekspor CSV yang aman dari formula injection.

## Alur Singkat

1. Buka menu **Analitik Pivot** di `/reports/pivot-analytics`.
2. Pilih **Dataset** (`Faktur Penjualan`, `Tagihan Pembelian`, atau `Baris Jurnal`).
3. Pilih **Dimensi baris** dan **Dimensi kolom** sesuai dataset, lalu pilih **Metrik**
   (`Jumlah` atau `Hitungan`).
4. Isi rentang **Tanggal dari** dan **Tanggal sampai** (maksimal 366 hari).
5. Tinjau tabel matriks pivot beserta total baris, total kolom, dan total keseluruhan.
6. Beralih ke tab **Grafik** untuk melihat visualisasi dan pilih jenis grafik **Batang**,
   **Batang Bertumpuk**, atau **Garis**.
7. Klik **Ekspor CSV** untuk mengunduh hasil pivot yang sedang tampil.
8. Klik **Atur Widget Dasbor** untuk membuka dialog tata letak widget milik akun Anda.

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `financial_dashboard` | Membuka halaman Analitik Pivot, membaca hasil pivot, dan mengekspor CSV |

Endpoint layout dasbor (`GET/PUT/DELETE /api/dashboard/layout`) tidak memerlukan izin modul karena
selalu dibatasi ke akun yang sedang login (`auth()->id()`) dan perusahaan aktif. Pengguna tidak
dapat membaca atau mengubah layout milik pengguna lain maupun layout perusahaan lain.

Seluruh data pivot dibatasi pada **perusahaan aktif** dan cabang pengguna. Pengguna dengan cabang
tunggal selalu dibatasi ke cabangnya meskipun mengirim parameter cabang lain.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| Analitik Pivot | `/reports/pivot-analytics` | Matriks pivot, grafik, ekspor CSV, dan pengaturan widget dasbor |

---

## Dataset & Dimensi

| Dataset | Dimensi yang diizinkan | Metrik |
|---|---|---|
| `sales_invoices` (Faktur Penjualan) | `month`, `branch`, `status`, `customer` | `sum` (grand total), `count` |
| `purchase_bills` (Tagihan Pembelian) | `month`, `branch`, `status`, `supplier` | `sum` (grand total), `count` |
| `journal_lines` (Baris Jurnal) | `month`, `branch`, `status`, `account_type` | `sum` (debit), `count` |

- **Faktur Penjualan** hanya memuat status selain `draft`, `cancelled`, dan `void`.
- **Tagihan Pembelian** hanya memuat status selain `draft`, `cancelled`, `void`, dan
  `pending_match_approval`.
- **Baris Jurnal** hanya memuat jurnal berstatus `posted`.
- Rentang tanggal wajib valid dan maksimal **366 hari**; rentang lebih panjang ditolak dengan
  `422` (`pivot_analytics.date_range_exceeded`).

### Batas Kardinalitas

Untuk menjaga keamanan skala, hasil dibatasi maksimal **50 baris** dan **12 kolom** secara
deterministik berdasarkan total menurun (seri diurutkan berdasarkan kunci). Baris atau kolom
selebihnya dilebur ke bucket **`other`** dan halaman menampilkan pemberitahuan pemotongan.

---

## Tata Letak Widget Dasbor

Dialog **Atur Widget Dasbor** terhubung ke `GET/PUT/DELETE /api/dashboard/layout` dan menyimpan
preferensi per pengguna per perusahaan:

1. Klik **Atur Widget Dasbor** untuk membuka dialog.
2. Gunakan sakelar **Tampil** untuk menampilkan atau menyembunyikan widget.
3. Pilih **Ukuran** widget (`Kecil`, `Sedang`, atau `Besar`).
4. Gunakan tombol **Naikkan** / **Turunkan** untuk mengubah urutan widget.
5. Klik **Simpan tata letak** untuk menyimpan preferensi Anda.
6. Klik **Kembalikan ke bawaan** untuk menghapus override dan kembali ke katalog default.

Widget baru yang ditambahkan ke katalog sistem otomatis muncul di akhir layout tersimpan tanpa
menimpa preferensi widget yang sudah ada.
