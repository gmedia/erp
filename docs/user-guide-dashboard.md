# Panduan: Dasbor

> **Disambiguasi dasbor:**
> - **Dasbor** (`/dashboard`) — ringkasan jumlah data master, ringkasan operasional, dan pintasan sesuai izin pengguna. Panduan ini.
> - **Dasbor Keuangan** (`/financial-dashboard`) — KPI keuangan / YoY. Lihat `user-guide-financial-dashboard.md`.
> - **Dasbor Umur Piutang** (`/aging-dashboard`) — aging AR/AP. Lihat `user-guide-aging-dashboard.md`.
> - **Dasbor Aset** (`/asset-dashboard`) — distribusi & peringatan aset. Lihat `user-guide-asset-dashboard.md`.
> - **Dasbor Pipeline** (`/pipeline-dashboard`) — pemantauan pipeline. Lihat panduan pipeline.

## Gambaran Umum

Dasbor adalah halaman beranda aplikasi setelah masuk. Halaman ini menampilkan kartu total data master, ringkasan operasional (widget), dan pintasan modul yang **disesuaikan dengan izin akses** pengguna. Data diambil dari `GET /api/dashboard` dan bersifat hanya baca.

Izin akses: **tidak ada izin khusus `dashboard`** (nama izin `dashboard` tidak ada di katalog izin). Setiap staf yang sudah login dapat membuka Dasbor. Namun, kartu, widget, dan pintasan modul hanya tampil bila pengguna memegang izin terkait. Selalu ada kartu **Persetujuan Menunggu** dan pintasan **Persetujuan Saya** untuk semua pengguna login.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Dasbor | `/dashboard` (root `/` mengarah ke sini) | Kartu total data master + ringkasan operasional + pintasan (semuanya mengikuti izin) + campuran data master bila lengkap |

## 1. Mengakses Dasbor

1. Masuk dengan akun staf (pengguna terautentikasi) milik perusahaan yang aktif.
2. Klik **Dasbor** di bilah samping, atau buka `/dashboard`. Tidak perlu izin khusus untuk membuka halaman ini.
3. Tunggu data termuat. Isi kartu dan tautan mengikuti perusahaan aktif, cabang yang dapat diakses (`view_all_branches` atau cabang karyawan), dan izin Anda.

### Lonceng Notifikasi di header

Ikon lonceng **Notifikasi** ada di bar atas Dasbor dan halaman aplikasi lainnya. Lencana angka menunjukkan jumlah notifikasi yang belum dibaca (`9+` bila lebih dari 9). Klik lonceng untuk membuka daftar notifikasi belum dibaca (paling banyak 5 terbaru). Klik **Buka** pada sebuah notifikasi untuk menandainya sudah dibaca dan membuka halaman tujuannya, atau klik **Tandai semua dibaca** untuk menandai seluruhnya. Label lonceng mengikuti bahasa yang Anda pilih.

## 2. Kartu Total Data Master (`data.totals`)

Respons API selalu memuat `data.totals` dengan empat kunci (`customers`, `employees`, `suppliers`, `assets`) yang dihitung hanya untuk perusahaan aktif dan batas cabang pengguna. Di tampilan halaman, tiap kartu hanya ditampilkan bila Anda memiliki izin modulnya:

| Kartu | Izin yang dibutuhkan untuk menampilkan | Arti |
|-------|----------------------------------------|------|
| Total Pelanggan | `customer` | Jumlah pelanggan di perusahaan aktif dan cakupan cabang Anda |
| Total Karyawan | `employee` | Jumlah karyawan dengan penempatan aktif di perusahaan/cabang tersebut |
| Total Pemasok | `supplier` | Jumlah pemasok di perusahaan aktif dan cakupan cabang Anda |
| Total Aset | `asset` | Jumlah aset di perusahaan aktif dan cakupan cabang Anda |

Angka diformat sesuai pengaturan regional aplikasi. Panel **Campuran data master** (`dashboard-mix`) hanya tampil bila Anda memiliki keempat izin master di atas (`customer`, `employee`, `supplier`, `asset`), sehingga komposisinya bermakna.

## 3. Ringkasan Operasional (`data.widgets`)

Selain `data.totals`, respons API memuat objek `data.widgets` yang hanya berisi widget yang diizinkan untuk Anda. Semua widget memakai agregat SQL ringan (tanpa menjalankan laporan keuangan atau snapshot stok yang berat) dan tetap dibatasi perusahaan aktif serta cakupan cabang Anda:

| Widget (`data.widgets`) | Izin pemicu (salah satu, kecuali disebut semua) | Isi dan tautan |
|-------------------------|--------------------------------------------------|----------------|
| `pending_approvals` | Semua pengguna login (berdasarkan penugasan persetujuan) | Jumlah langkah persetujuan yang menunggu keputusan Anda (sama dengan penghitung Persetujuan Saya) → `/my-approvals` |
| `ar_overview` | `customer_invoice`, `ar_outstanding_report`, atau `ar_aging_report` | Jumlah faktur terbuka (`sent`, `partially_paid`, `overdue`) dan total `amount_due` → `/customer-invoices` (bila berizin `customer_invoice`), `/reports/ar-outstanding` (bila berizin `ar_outstanding_report`), atau `/reports/ar-aging` |
| `ap_overview` | `supplier_bill` atau `ap_outstanding_report` | Jumlah tagihan pemasok terbuka (`confirmed`, `partially_paid`, `overdue`) dan total `amount_due` → `/supplier-bills` atau `/reports/ap-outstanding` |
| `finance_overview` | `journal_entry`, `financial_dashboard`, atau `income_statement_report` | Jumlah jurnal terposting (`posted`) dan draf (`draft`) bulan berjalan dari header jurnal (agregat ringan, tanpa menjumlahkan baris GL di beranda) → `/financial-dashboard` (bila berizin `financial_dashboard`), `/journal-entries` (bila berizin `journal_entry`), atau `/reports/income-statement` |
| `sales_overview` | `sales_order` | Jumlah pesanan penjualan bulan berjalan dan yang berstatus `confirmed` → `/sales-orders` |
| `purchasing_overview` | `purchase_order` | Jumlah PO status terbuka (`draft`, `pending_approval`, `confirmed`, `partially_received`) → `/purchase-orders` |
| `inventory_overview` | `stock_monitor` | Jumlah produk berstatus `active` (bukan snapshot stok) → `/stock-monitor` |

Dasbor beranda **tidak menampilkan nominal penggajian**, termasuk ketika pengguna hanya memiliki izin `hr_payroll` atau tanpa izin `hr_payroll.view_sensitive`.

## 4. Pintasan Modul (`data.shortcuts`)

Kartu **Pintasan** (`dashboard-shortcuts`) selalu tampil dan berisi daftar `data.shortcuts` dari server yang difilter ulang di sisi klien sesuai izin:

| Pintasan | Izin yang dibutuhkan | Tujuan |
|----------|----------------------|--------|
| Persetujuan Saya (`my-approvals`) | Semua pengguna login | `/my-approvals` |
| Pesanan Pembelian (`purchase-orders`) | `purchase_order` | `/purchase-orders` |
| Pemantauan Stok (`stock-monitor`) | `stock_monitor` | `/stock-monitor` |
| Faktur Pelanggan (`customer-invoices`) | `customer_invoice` | `/customer-invoices` |
| Tagihan Pemasok (`supplier-bills`) | `supplier_bill` | `/supplier-bills` |
| Pesanan Penjualan (`sales-orders`) | `sales_order` | `/sales-orders` |
| Jurnal Umum (`journal-entries`) | `journal_entry` | `/journal-entries` |
| Dasbor Keuangan (`financial-dashboard`) | `financial_dashboard` | `/financial-dashboard` |
| Pemantauan Persetujuan (`approval-monitoring`) | `approval_monitoring` | `/approval-monitoring` |
| Cek Kesehatan Bisnis (`business-health-check`) | `business_health_check.view` | `/reports/business-health-check` |
| Produk (`products`) | `product` | `/products` |
| Karyawan (`employees`) | `employee` | `/employees` |
| Pelanggan (`customers`) | `customer` | `/customers` |
| Pemasok (`suppliers`) | `supplier` | `/suppliers` |
| Aset (`assets`) | `asset` | `/assets` |

### Tampilan untuk pengguna dengan izin sedikit

Jika Anda hanya memiliki sedikit izin (misalnya tanpa izin master maupun modul transaksi), halaman tetap tersusun rapi: tidak ada kartu master yang tidak diizinkan, kartu Campuran data master disembunyikan, dan yang tampil adalah ringkasan **Persetujuan Menunggu** beserta kartu **Pintasan** berisi **Persetujuan Saya**.

## 5. Sumber Data & Galat

- API: `GET /api/dashboard` (milik grup route `auth:sanctum`, tanpa middleware `permission:` khusus) → `data.totals`, `data.widgets`, dan `data.shortcuts` sebagai kunci saudara di dalam `data`.
- Batas perusahaan dan cabang berlaku untuk seluruh perhitungan `totals` maupun `widgets` (mengikuti `CompanyQueryScope`, cakupan cabang `ResolvesBranchScope`, dan `EmployeeCompanyQueryScope`).
- Jika permintaan gagal, banner galat ditampilkan dengan tombol **Refresh** untuk memuat ulang.

## FAQ

**Q: Kenapa kolega saya melihat kartu atau pintasan berbeda?**  
A: Kartu data master, widget operasional, dan pintasan modul mengikuti izin aktual karyawan (`employee_permission`). Template preset izin hanya salinan awal izin, jadi tampilan berbeda mengikuti izin yang benar-benar dimiliki.

**Q: Kenapa tidak ada Laba Bersih atau Arus Kas lengkap di Dasbor?**  
A: Analisis laba/rugi, arus kas, dan KPI keuangan menyeluruh tetap di **Dasbor Keuangan** (`/financial-dashboard`, izin `financial_dashboard`). Ringkasan jurnal bulan berjalan di Dasbor hanya tampil bila Anda berizin jurnal, dasbor keuangan, atau laporan laba rugi.

**Q: Apakah saya bisa filter tahun fiskal di sini?**  
A: Tidak. Filter tahun fiskal ada di Dasbor Keuangan dan laporan keuangan.

**Q: Izin akses apa yang dibutuhkan?**  
A: Hanya perlu login sebagai staf. Tidak ada izin bernama `dashboard`. Untuk KPI keuangan lengkap dibutuhkan `financial_dashboard`, dan untuk laporan laba rugi dibutuhkan `income_statement_report`.

## Lihat Juga

- `docs/user-guide-financial-dashboard.md`
- `docs/user-guide-aging-dashboard.md`
- `docs/user-guide-asset-dashboard.md`
- `docs/user-guide-my-approvals.md`
