# Panduan: Kategori Aset

## Gambaran Umum

Kategori Aset adalah modul untuk mengklasifikasi aset berdasarkan jenis atau kelompok. Setiap kategori aset memiliki kode unik, nama, dan nilai default useful life (masa manfaat dalam bulan) yang digunakan untuk perhitungan depresiasi otomatis.

Kategori aset menjadi fondasi untuk:
- Pengelompokan aset di Manajemen Aset
- Penentuan default masa manfaat untuk Model Aset
- Perhitungan depresiasi bulanan di Penyusutan Aset

## Menu & Navigasi

| Menu | URL | Izin Akses |
|------|-----|------------|
| Kategori Aset | `/asset-categories` | `asset_category` |

Modul ini berada di grup menu **Aset** dan dapat diakses melalui navigasi bilah samping.

## 1. Menampilkan Daftar Kategori Aset

Halaman utama Kategori Aset menampilkan tabel dengan kolom:

| Kolom | Deskripsi | Dapat Diurutkan |
|-------|-----------|-----------------|
| Code | Kode unik kategori aset | Ya |
| Name | Nama kategori aset | Ya |
| Default Useful Life (Months) | Masa manfaat default dalam bulan | Ya |
| Created At | Tanggal pembuatan catatan | Ya |
| Updated At | Tanggal terakhir diubah | Ya |

**Fitur tabel:**
- Pengurutan: klik judul kolom untuk mengurutkan menaik/menurun
- Penomoran halaman: navigasi halaman dengan kontrol di bagian bawah tabel
- Pemilihan baris: kotak centang di kolom pertama untuk seleksi batch (tanpa kotak centang di judul kolom)

### 1.1 Mencari Kategori Aset

Gunakan kolom pencarian di bilah alat atas tabel untuk memfilter data.

Ketik kata kunci dan tekan Enter. Sistem akan memfilter hasil berdasarkan kode atau nama kategori.

### 1.2 Melihat Rincian Kategori Aset

Klik tombol **Lihat** (ikon mata) pada baris kategori untuk membuka dialog rincian.

Dialog menampilkan:
- Code
- Name
- Default Useful Life (dengan akhiran "bulan")
- Created At (format lokal)
- Updated At (format lokal)

## 2. Menambah Kategori Aset Baru

Klik tombol **Tambah Kategori Aset** di bilah alat atas tabel.

Formulir isian memiliki 3 kolom:

| Kolom | Tipe | Wajib | Petunjuk Isian |
|-------|------|-------|----------------|
| Code | Teks | Ya | mis. KND |
| Name | Teks | Ya | mis. Kendaraan |
| Default Useful Life (Months) | Angka | Ya | mis. 48 |

**Catatan kolom:**
- **Code**: Kode singkat unik untuk identifikasi kategori. Gunakan format konsisten (misal 3-4 karakter huruf besar).
- **Name**: Nama deskriptif kategori aset.
- **Masa Manfaat Default (Bulan)**: Nilai default masa manfaat dalam bulan. Angka ini akan digunakan sebagai default saat membuat Model Aset atau saat menjalankan depresiasi untuk aset yang tidak memiliki masa manfaat eksplisit.

Setelah isi semua kolom, klik **Simpan**. Dialog akan tertutup dan kategori baru muncul di tabel.

## 3. Mengubah Kategori Aset

Klik tombol **Ubah** (ikon pensil) pada baris kategori yang ingin diubah.

Dialog Ubah akan terbuka dengan nilai yang ada. Ubah kolom yang diperlukan dan klik **Simpan**.

Perubahan pada Masa Manfaat Default tidak akan mempengaruhi secara retroaktif aset yang sudah ada. Aset yang ada tetap menggunakan masa manfaat yang sudah diset pada saat registrasi.

## 4. Menghapus Kategori Aset

Klik tombol **Hapus** (ikon tempat sampah) pada baris kategori.

Sistem akan menampilkan konfirmasi:

> "Tindakan ini tidak dapat dibatalkan. Catatan kategori aset [nama kategori] akan dihapus permanen."

Klik **Hapus** untuk konfirmasi atau **Batal** untuk membatalkan.

**Penting:** Kategori yang sudah digunakan oleh Aset atau Model Aset tidak dapat dihapus. Sistem akan memblokir penghapusan dengan pesan galat jika ada referensi.

## 5. Ekspor Data Kategori Aset

Klik tombol **Ekspor** di bilah alat untuk mengunduh data dalam format Excel (.xlsx).

File ekspor berisi kolom:
- ID
- Code
- Name
- Default Useful Life (Months)
- Created At
- Updated At

Endpoint ekspor: `/api/asset-categories/export`

## FAQ & Tips

### Apakah Masa Manfaat Default bisa berbeda per aset?

Ya. Nilai di kategori hanya default. Saat registrasi aset individual, pengguna dapat mengisi masa manfaat yang berbeda dari default kategori.

### Kategori aset apa yang umum digunakan?

Contoh kategori dengan masa manfaat tipikal:
- Kendaraan (KND): 48-60 bulan
- Peralatan Kantor (PRK): 36 bulan
- Komputer & Peralatan IT (IT): 24-36 bulan
- Bangunan (BGN): 240-360 bulan
- Tanah (TNH): tidak ada depresiasi (useful life = 0 atau tidak diisi)

### Bagaimana jika kategori sudah digunakan oleh banyak aset?

Kategori yang sudah memiliki aset terkait tidak bisa dihapus. Solusi:
1. Nonaktifkan kategori dengan mengubah nama atau kode (opsional)
2. Buat kategori baru untuk kebutuhan klasifikasi berbeda
3. Kosongkan masa manfaat default jika kategori tidak relevan untuk depresiasi

### Bisakah satu aset memiliki beberapa kategori?

Tidak. Setiap aset hanya memiliki satu kategori. Untuk klasifikasi tambahan, gunakan kolom lain seperti Departemen, Cabang, atau atribut khusus.

### Apa hubungan kategori dengan Model Aset?

Model Aset dapat mengacu pada kategori untuk mewarisi masa manfaat default. Saat membuat Model Aset baru, pilih kategori dan sistem akan mengisi otomatis masa manfaat default dari kategori tersebut.

### Apakah kategori mempengaruhi perhitungan depresiasi?

Ya. Penyusutan Aset menggunakan useful life untuk menghitung depresiasi bulanan:
- Rumus: `(Cost - Salvage Value) / Useful Life Months`
- Aset tanpa useful life eksplisit akan menggunakan default dari kategori

**Q:** Bagaimana cara membuat kategori aset baru dengan benar?

**J:** Klik tombol **Tambah Kategori Aset** di bilah alat. Isi tiga kolom wajib: Code (kode unik, disarankan 3-4 karakter huruf besar seperti "KND" untuk Kendaraan), Name (nama deskriptif seperti "Kendaraan Operasional"), dan Masa Manfaat Default dalam bulan (misal 48 untuk 4 tahun). Klik **Simpan**. Kategori akan langsung muncul di tabel. Pastikan Code tidak duplikat dengan kategori yang sudah ada karena sistem akan menolak kode yang sama.

**Q:** Apa pengaruh Masa Manfaat Default terhadap perhitungan penyusutan aset?

**J:** Masa Manfaat Default (useful life) adalah nilai default dalam satuan bulan yang digunakan saat menghitung depresiasi bulanan aset. Rumusnya: `(Harga Perolehan - Nilai Residu) / Masa Manfaat (bulan)`. Nilai ini hanya default -- saat registrasi aset individual, pengguna dapat mengganti masa manfaat dengan nilai yang berbeda. Jika aset tidak memiliki masa manfaat eksplisit, sistem akan mengambil nilai dari kategori aset yang terkait.

**Q:** Bagaimana cara mencari dan memfilter kategori aset dengan cepat?

**J:** Gunakan kolom pencarian di bagian atas bilah alat tabel. Ketik kode atau nama kategori lalu tekan Enter. Sistem akan memfilter hasil yang mengandung kata kunci tersebut. Untuk pengurutan, klik judul kolom (Code, Name, Default Useful Life, Created At, Updated At) untuk mengurutkan menaik atau menurun. Kombinasikan pencarian dan pengurutan untuk menemukan kategori yang diinginkan dengan cepat.

**Q:** Apakah kategori aset bisa dihapus jika sudah digunakan oleh aset atau model aset?

**J:** Tidak bisa. Sistem akan memblokir penghapusan dan menampilkan pesan galat jika kategori sudah memiliki referensi dari tabel Aset atau Model Aset. Ini adalah mekanisme keamanan untuk menjaga integritas data. Jika kategori sudah tidak relevan, Anda dapat mengubah nama atau kodenya sebagai penanda, atau membuat kategori baru untuk kebutuhan klasifikasi yang berbeda.

**Q:** Bagaimana cara mengekspor data kategori aset ke Excel?

**J:** Klik tombol **Ekspor** di bilah alat atas tabel. Sistem akan mengunduh file Excel (.xlsx) yang berisi seluruh data kategori aset sesuai filter dan pencarian yang sedang aktif. Kolom yang diekspor meliputi: ID, Code, Name, Default Useful Life (Months), Created At, dan Updated At. File dapat langsung dibuka di Microsoft Excel, Google Sheets, atau aplikasi lembar kerja lainnya.

**Q:** Apa hubungan antara kategori aset dengan modul Aset dan Model Aset?

**J:** Kategori aset adalah data master yang menjadi acuan untuk dua modul lain: (1) **Aset** -- setiap aset wajib memiliki satu kategori yang menentukan kelompok aset tersebut, (2) **Model Aset** -- saat membuat model aset baru, pilih kategori dan sistem akan otomatis mengisi masa manfaat default dari kategori tersebut. Kategori juga mempengaruhi laporan dan perhitungan depresiasi karena sistem mengelompokkan aset berdasarkan kategori.

**Q:** Tips penamaan kode dan nama kategori yang baik?

**J:** Untuk kode (Code): gunakan 3-4 karakter huruf besar yang singkat dan mudah diingat. Contoh: "KND" untuk Kendaraan, "BGN" untuk Bangunan, "IT" untuk Peralatan IT, "PRK" untuk Peralatan Kantor. Hindari spasi dan karakter khusus. Untuk nama (Name): gunakan kata benda deskriptif yang jelas membedakan satu kategori dengan lainnya. Contoh: "Kendaraan Operasional" lebih baik daripada hanya "Kendaraan". Konsistensi penamaan memudahkan pencarian dan pelaporan.

**Q:** Apa yang terjadi jika Masa Manfaat Default diubah setelah ada aset yang terdaftar dalam kategori tersebut?

**J:** Perubahan Masa Manfaat Default pada kategori TIDAK akan mempengaruhi aset yang sudah terdaftar sebelumnya (tidak retroaktif). Aset yang sudah ada tetap menggunakan masa manfaat yang diset pada saat registrasi. Nilai baru hanya akan digunakan sebagai default untuk aset atau model aset yang dibuat setelah perubahan. Jika ingin mengubah masa manfaat aset yang ada, Anda harus mengubah data aset tersebut satu per satu melalui modul Aset.

**Q:** Bagaimana jika saya tidak ingin suatu kategori aset disusutkan (misalnya Tanah)?

**J:** Isi Masa Manfaat Default dengan angka 0 (nol) atau kosongkan kolom tersebut. Aset dengan masa manfaat 0 tidak akan diproses dalam perhitungan depresiasi bulanan. Kategori seperti Tanah umumnya tidak disusutkan karena tidak mengalami penurunan nilai seiring waktu. Pastikan Anda memahami kebijakan akuntansi perusahaan sebelum menonaktifkan depresiasi untuk suatu kategori.

**Q:** Berapa jumlah maksimal kategori aset yang bisa dibuat?

**J:** Tidak ada batasan jumlah kategori aset yang dapat dibuat dalam sistem. Namun disarankan untuk menjaga jumlah kategori tetap terkelola dan tidak terlalu banyak agar klasifikasi tetap jelas. Idealnya satu kategori mewakili satu kelompok aset yang memiliki karakteristik dan masa manfaat serupa. Terlalu banyak kategori dapat mempersulit pelaporan dan analisis aset.
