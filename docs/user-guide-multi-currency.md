# Panduan: Multi-Mata Uang

## Gambaran Umum

Multi-Mata Uang adalah fitur lintas modul yang mengatur mata uang yang digunakan dalam transaksi keuangan di sistem ERP. Saat ini, sistem hanya mendukung satu mata uang yaitu **Indonesian Rupiah (IDR)**. Fitur ini bukan modul CRUD mandiri, melainkan constraint sistem yang diterapkan di seluruh modul transaksi: Pesanan Pembelian, Tagihan Pemasok, Faktur Pelanggan, Pembayaran Utang, Penerimaan Piutang, dan Aset.

Setiap transaksi yang melibatkan nilai uang secara otomatis menggunakan IDR. Sistem akan menolak masukan dengan mata uang selain IDR, baik melalui formulir manual maupun impor Excel. Pengaturan mata uang dapat dilihat di halaman Pengaturan Admin, namun saat ini hanya IDR yang tersedia sebagai pilihan.

Dukungan multi-mata uang penuh (multiple currency) direncanakan pada roadmap mendatang (H3-Wave2), yang akan memungkinkan transaksi dalam berbagai mata uang asing dengan mekanisme foreign exchange (FX).

## Menu & Navigasi

Fitur Multi-Mata Uang tidak memiliki menu tersendiri di bilah samping. Pengaturan mata uang dapat diakses melalui halaman Pengaturan Admin.

| Menu | URL | Izin Akses / Fungsi |
|------|-----|-----------------------|
| Pengaturan Admin | `/admin-settings` | `admin_setting` — mengelola pengaturan regional termasuk mata uang |

Modul-modul transaksi yang menggunakan mata uang:

| Modul | URL | Mata Uang Tersedia |
|-------|-----|---------------------|
| Pesanan Pembelian | `/purchase-orders` | IDR |
| Tagihan Pemasok | `/supplier-bills` | IDR |
| Faktur Pelanggan | `/customer-invoices` | IDR |
| Pembayaran Utang | `/ap-payments` | IDR |
| Penerimaan Piutang | `/ar-receipts` | IDR |
| Aset | `/assets` | IDR |

## 1. Melihat Pengaturan Mata Uang

1. Buka halaman **Pengaturan Admin** dari menu bilah samping atau buka `/admin-settings`.

2. Pada tab **Regional**, temukan kolom **Mata Uang**.

3. Nilai saat ini adalah **IDR** (Indonesian Rupiah). Kolom ini bersifat hanya baca dan hanya menerima IDR sebagai nilai yang valid.

4. Klik **Simpan** untuk menyimpan pengaturan. Jika Anda mencoba mengganti ke mata uang lain (misalnya USD), sistem akan menolak dengan pesan validasi.

## 2. Mata Uang pada Formulir Transaksi

Saat membuat atau mengubah transaksi, kolom mata uang secara otomatis diisi dengan **IDR** dan disembunyikan dari tampilan formulir. Anda tidak perlu memilih mata uang secara manual.

Berikut daftar formulir transaksi yang menerapkan aturan ini:

- Formulir Pesanan Pembelian
- Formulir Tagihan Pemasok
- Formulir Faktur Pelanggan
- Formulir Pembayaran Utang
- Formulir Penerimaan Piutang
- Formulir Aset

Semua formulir menggunakan validasi yang sama: mata uang harus IDR. Jika ada percobaan mengirim data dengan mata uang selain IDR (misalnya melalui API), sistem akan mengembalikan galat 422 (Unprocessable Entity).

## 3. Melihat Mata Uang pada Rincian Transaksi

Meskipun kolom mata uang disembunyikan di formulir, Anda tetap dapat melihat informasi mata uang pada halaman rincian atau dialog Lihat setiap transaksi.

1. Buka halaman daftar transaksi (misalnya `/purchase-orders`).

2. Klik ikon **Lihat** (mata) pada salah satu baris transaksi.

3. Pada dialog atau halaman rincian, cari label **Mata Uang** yang menampilkan nilai **IDR**.

Informasi ini disediakan untuk transparansi dan keperluan audit.

## 4. Mata Uang pada DataTable dan Kolom

Pada setiap modul transaksi, kolom **Mata Uang** tersedia di DataTable dan dapat digunakan untuk pengurutan serta pemfilteran.

1. Buka halaman daftar transaksi.

2. Kolom **Mata Uang** ditampilkan di tabel. Anda dapat mengklik judul kolom untuk mengurutkan berdasarkan mata uang.

3. Saat ini semua transaksi akan menampilkan **IDR** pada kolom ini.

## 5. Mata Uang pada Ekspor Excel

Saat melakukan ekspor data ke Excel, kolom mata uang akan selalu disertakan dalam file hasil ekspor.

1. Buka halaman daftar transaksi yang ingin diekspor.

2. Klik tombol **Ekspor** pada bilah alat.

3. File Excel yang dihasilkan akan memiliki kolom **Mata Uang** dengan nilai **IDR** untuk setiap baris transaksi.

Kolom ini berguna untuk keperluan audit dan pelaporan.

## 6. Impor Excel dan Validasi Mata Uang

Saat mengimpor data melalui Excel (untuk modul yang mendukung impor), sistem akan memeriksa kolom mata uang pada setiap baris data.

1. Siapkan file Excel dengan format yang sesuai. Pastikan kolom **Mata Uang** (jika ada) diisi dengan **IDR**.

2. Buka halaman daftar transaksi dan klik tombol **Impor**.

3. Unggah file Excel. Sistem akan memvalidasi setiap baris.

4. Jika terdapat baris dengan mata uang selain IDR, baris tersebut akan **ditolak** dan sistem akan menampilkan pesan galat yang menjelaskan baris mana yang bermasalah.

5. Hanya baris dengan mata uang IDR yang akan diproses dan dimasukkan ke database.

## 7. Izin Akses

Fitur Multi-Mata Uang menggunakan izin akses yang sudah ada di masing-masing modul transaksi. Tidak ada izin akses khusus untuk mengelola mata uang secara terpisah.

| Izin Akses | Fungsi |
|------------|--------|
| `admin_setting` | Mengakses halaman Pengaturan Admin untuk melihat pengaturan mata uang |
| `purchase_order_create` | Membuat Pesanan Pembelian (otomatis IDR) |
| `purchase_order_update` | Mengubah Pesanan Pembelian (otomatis IDR) |
| `supplier_bill_create` | Membuat Tagihan Pemasok (otomatis IDR) |
| `supplier_bill_update` | Mengubah Tagihan Pemasok (otomatis IDR) |
| `customer_invoice_create` | Membuat Faktur Pelanggan (otomatis IDR) |
| `customer_invoice_update` | Mengubah Faktur Pelanggan (otomatis IDR) |
| `ap_payment_create` | Membuat Pembayaran Utang (otomatis IDR) |
| `ap_payment_update` | Mengubah Pembayaran Utang (otomatis IDR) |
| `ar_receipt_create` | Membuat Penerimaan Piutang (otomatis IDR) |
| `ar_receipt_update` | Mengubah Penerimaan Piutang (otomatis IDR) |
| `asset_create` | Membuat Aset (otomatis IDR) |
| `asset_update` | Mengubah Aset (otomatis IDR) |
| Izin ekspor | Ekspor Excel — kolom mata uang selalu disertakan |

## FAQ & Tips

**Q:** Mengapa sistem hanya mendukung mata uang IDR?

**J:** Saat ini sistem ini masih dalam tahap pengembangan awal untuk fitur multi-mata uang. Dukungan penuh untuk berbagai mata uang asing beserta mekanisme foreign exchange (FX) direncanakan pada roadmap H3-Wave2. Sementara itu, seluruh transaksi menggunakan IDR sebagai mata uang tunggal.

**Q:** Apa yang terjadi jika saya mencoba memasukkan mata uang selain IDR melalui API?

**J:** Sistem akan menolak permintaan tersebut dengan respons HTTP 422 (Unprocessable Entity). Pesan galat akan menjelaskan bahwa mata uang yang dimasukkan tidak didukung. Validasi ini diterapkan di level backend pada setiap permintaan formulir transaksi.

**Q:** Bagaimana cara melihat mata uang pada transaksi yang sudah ada?

**J:** Buka halaman daftar transaksi, klik ikon Lihat pada transaksi yang ingin dilihat. Pada dialog rincian, akan tampil label **Mata Uang: IDR**. Anda juga dapat melihat kolom Mata Uang pada DataTable utama atau pada file hasil ekspor Excel.

**Q:** Apakah multi-mata uang akan didukung di masa mendatang?

**J:** Ya, dukungan multi-mata uang penuh (multiple currency dengan foreign exchange) ada dalam roadmap pengembangan sistem ini. Fitur ini akan memungkinkan transaksi dalam berbagai mata uang asing dengan konversi otomatis berdasarkan kurs yang berlaku.

**Q:** Mengapa kolom mata uang tidak muncul di formulir transaksi?

**J:** Karena saat ini hanya IDR yang didukung, kolom mata uang disembunyikan (hidden) dari tampilan formulir untuk mengurangi kebingungan pengguna. Nilai IDR otomatis dikirim bersama data formulir. Kolom ini akan muncul kembali sebagai daftar pilihan mata uang saat fitur multi-mata uang penuh sudah tersedia.

**Q:** Bagaimana cara impor Excel menangani kolom mata uang?

**J:** Sistem memiliki mekanisme CurrencyGuard yang memeriksa setiap baris data dalam file Excel. Baris dengan mata uang selain IDR akan ditolak dan tidak dimasukkan ke database. Pastikan kolom Mata Uang pada file Excel Anda diisi dengan IDR. Jika kolom Mata Uang tidak ada, sistem akan menggunakan IDR sebagai bawaan.

**Q:** Apa perbedaan antara base_currency dan mata uang tampilan?

**J:** Base currency (IDR) adalah mata uang dasar yang digunakan untuk menyimpan nilai di database dan melakukan kalkulasi internal. Mata uang tampilan adalah mata uang yang ditampilkan ke pengguna. Saat ini keduanya sama (IDR). Ketika fitur multi-mata uang penuh tersedia, base currency tetap IDR sementara mata uang tampilan bisa berbeda sesuai pilihan pengguna, dengan konversi otomatis berdasarkan kurs.

**Q:** Apakah data transaksi saya aman jika mata uang berubah di masa depan?

**J:** Ya, setiap transaksi menyimpan nilai mata uangnya sendiri di kolom `currency` pada tabel database. Ketika fitur multi-mata uang diaktifkan di masa depan, transaksi yang sudah ada dengan mata uang IDR tidak akan terpengaruh. Data historis tetap utuh dan dapat diaudit.

**Q:** Apakah saya bisa mengubah pengaturan mata uang di Pengaturan Admin?

**J:** Saat ini kolom Mata Uang di Pengaturan Admin hanya menerima nilai IDR. Jika Anda mencoba menyimpan dengan nilai lain, sistem akan menolak dengan pesan validasi. Kolom ini disediakan sebagai persiapan untuk fitur multi-mata uang mendatang.

**Q:** Modul apa saja yang terpengaruh oleh pengaturan mata uang?

**J:** Enam modul transaksi utama: Pesanan Pembelian, Tagihan Pemasok, Faktur Pelanggan, Pembayaran Utang, Penerimaan Piutang, dan Aset. Setiap modul ini memiliki kolom `currency` di database, validasi IDR di formulir, dan tampilan mata uang di DataTable serta dialog Lihat.

**Q:** Apakah laporan keuangan (Neraca, Laba Rugi, dll) terpengaruh oleh mata uang?

**J:** Seluruh laporan keuangan menggunakan IDR sebagai mata uang pelaporan. Karena semua transaksi saat ini dalam IDR, tidak ada konversi mata uang yang diperlukan dalam perhitungan laporan. Ketika fitur multi-mata uang tersedia, laporan akan mendukung konversi otomatis ke base currency.
