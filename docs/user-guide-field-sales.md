# Panduan: Kunjungan Field Sales

> Panduan ini mencakup modul **Kunjungan Field Sales** (Track 6C): check-in/check-out dengan
> koordinat GPS, persetujuan (consent) dan retensi data pribadi (UU PDP), foto kunjungan, serta
> pembatasan akses lintas perusahaan dan cabang. Data demo tersedia lewat seeder
> `DemoFieldSalesSeeder` (lihat bagian **Data Demo**).

## Gambaran Umum

Halaman **Kunjungan Field Sales** (`/field-sales/visits`) mencatat aktivitas sales lapangan:
lokasi check-in dan check-out, pelanggan atau prospek yang dikunjungi, tujuan dan catatan,
persetujuan lokasi, foto kunjungan, serta linimasa aktivitas.

Setiap kunjungan terikat pada **perusahaan aktif** dan **cabang** sales. Data milik perusahaan
atau cabang lain tidak pernah muncul di daftar dan tidak dapat diakses lewat URL langsung.

| Status | Arti |
|---|---|
| `planned` | Kunjungan direncanakan dan belum check-in |
| `checked_in` | Sales sudah check-in dan kunjungan masih aktif |
| `completed` | Kunjungan sudah check-out |
| `cancelled` | Kunjungan dibatalkan sebelum selesai |

Hanya boleh ada **satu kunjungan aktif (`checked_in`) per sales user** pada saat yang sama.
Kunjungan yang dibatalkan atau selesai tidak dapat menerima foto baru.

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `field_sales_visit` | Membuka daftar dan detail kunjungan, melihat koordinat GPS dan metadata foto |
| `field_sales_visit.create` | Melakukan check-in kunjungan baru |
| `field_sales_visit.edit` | Check-out, membatalkan kunjungan, memperbarui catatan, dan melampirkan foto |
| `view_all_branches` | Melihat kunjungan seluruh cabang dalam perusahaan aktif dan check-out kunjungan sales lain |

Catatan penting:

- Semua endpoint memerlukan izin induk `field_sales_visit`. Izin aksi (`.create` / `.edit`)
  diperiksa di server, bukan hanya disembunyikan di antarmuka.
- Check-out, pembatalan, perubahan catatan, dan lampiran foto hanya dapat dilakukan oleh
  **pemilik kunjungan** atau pengguna dengan `view_all_branches`.
- Pembatalan, perubahan catatan, dan lampiran foto memerlukan `field_sales_visit.edit` serta
  kunjungan berada di cabang dan perusahaan yang sama.
- Check-in dengan `sales_user_id` milik sales lain hanya diizinkan untuk pengguna dengan
  `view_all_branches`; target wajib berada di perusahaan dan cabang kunjungan yang sama.
- Pengguna tanpa izin `field_sales_visit` tidak dapat membuka halaman atau memanggil API
  kunjungan (403 `permission.denied`).

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| CRM > Field Sales Visits | `/field-sales/visits` | Daftar, filter, check-in, detail, foto, check-out, dan pembatalan kunjungan |

Tombol bantuan halaman mengarah ke panduan ini pada bagian **Check-in dan Check-out**.

---

## Check-in dan Check-out

### Check-in

1. Buka `/field-sales/visits` lalu klik **Check-in Baru**.
2. Pilih **Pelanggan** dan/atau **Prospek CRM** (opsional). Keduanya harus berasal dari cabang
   dan perusahaan yang sama dengan kunjungan. Bila berbeda, server menolak dengan 422
   `field_sales.customer_branch_mismatch` atau `field_sales.lead_branch_mismatch`.
3. Isi **Tujuan** dan **Catatan** bila diperlukan.
4. Isi lokasi kunjungan dengan salah satu cara:
   - klik **Ambil Lokasi Saat Ini** agar browser mengisi lintang, bujur, dan akurasi secara
     otomatis; atau
   - masukkan **Lintang**, **Bujur**, dan **Akurasi (m)** secara manual.
5. Centang persetujuan lokasi: *Saya menyetujui pengumpulan data lokasi dan kunjungan untuk
   pelaporan sales lapangan.*
6. Klik **Check-in**. Bila berhasil, kunjungan muncul di daftar dengan status **Sudah Check-in**.

Aturan koordinat:

| Kolom | Rentang / aturan |
|---|---|
| Lintang | `-90` sampai `90` |
| Bujur | `-180` sampai `180` |
| Akurasi (m) | `0` sampai `100000`, opsional |
| Persetujuan | Wajib (`consent_given` bernilai benar) |

Nilai `0` untuk lintang/bujur valid. Nilai di luar rentang, kosong, atau bukan angka ditolak
dengan 422 pada kolom terkait.

### Check-out

1. Pada baris kunjungan berstatus **Sudah Check-in**, buka menu **Aksi** lalu pilih
   **Check-out** (atau buka **Detail** lalu klik **Check-out**).
2. Isi **Lintang** dan **Bujur** lokasi check-out; keduanya wajib dan tunduk pada rentang yang
   sama dengan check-in.
3. Isi **Catatan** bila perlu, lalu klik **Check-out**.
4. Status berubah menjadi **Selesai** dan linimasa mencatat waktu serta koordinat check-out.

Hanya kunjungan `checked_in` yang dapat di-check-out. Kunjungan `completed` atau `cancelled`
ditolak dengan 422 `field_sales.visit_not_checked_in`.

### Pembatalan

1. Buka **Aksi > Batalkan Kunjungan** pada kunjungan `planned` atau `checked_in`.
2. Tulis **Alasan Pembatalan** (wajib), lalu klik **Batalkan Kunjungan**.
3. Status berubah menjadi **Dibatalkan**. Kunjungan `completed` tidak dapat dibatalkan
   (422 `field_sales.visit_not_cancellable`).

### Batasan satu kunjungan aktif

Bila sales masih memiliki kunjungan `checked_in`, check-in baru ditolak dengan 422
`field_sales.visit_already_active`. Selesaikan (check-out) atau batalkan kunjungan aktif terlebih
dahulu.

---

## Consent & Retensi (UU PDP)

Koordinat GPS, foto, dan catatan kunjungan merupakan data pribadi. Modul menerapkan aturan
berikut:

- **Persetujuan wajib.** Check-in tanpa persetujuan ditolak (422 `field_sales.consent_required`).
  Saat check-in berhasil, sistem mencatat `consent_given_at` sama dengan waktu check-in.
- **Retensi terbatas.** `retention_until` dihitung dari waktu check-in ditambah
  `field_sales.retention_months` (default **24 bulan**). Nilai dapat diatur per instalasi lewat
  environment `FIELD_SALES_RETENTION_MONTHS` pada `config/field_sales.php`. Nilai konfigurasi
  yang tidak positif otomatis memakai 24 bulan.
- **Penegakan retensi.** Command `field-sales:prune-expired` menghapus kunjungan yang melewati
  `retention_until` beserta foto (baris DB dan berkas di disk privat) serta aktivitas CRM-nya.
  Command ini dijadwalkan harian lewat scheduler Laravel (`routes/console.php`). Untuk audit
  tanpa menghapus data, jalankan `sail artisan field-sales:prune-expired --dry-run`. Pastikan
  scheduler (`sail artisan schedule:work` atau cron `schedule:run`) aktif di server.
- **Penyimpanan foto privat.** Foto kunjungan disimpan pada disk privat (`export_private`) di
  folder `field-sales/visit-photos` tanpa URL publik. Berkas hanya dapat dipakai lewat token
  chunk upload ber-purpose `field_sales_visit_photo`.
- **Koordinat dibatasi.** Lintang, bujur, akurasi, dan koordinat foto hanya diekspos kepada
  pengguna yang memiliki izin `field_sales_visit`.
- **Isolasi data.** Kunjungan dan foto perusahaan lain tidak pernah masuk daftar; membuka
  kunjungan perusahaan lain lewat URL menghasilkan 403 `company.scope_forbidden`. Kunjungan
  cabang lain dalam perusahaan yang sama menghasilkan **404** (tidak membocorkan keberadaan
  data).

---

## Foto Kunjungan

1. Buka **Detail** pada baris kunjungan.
2. Pada bagian **Galeri Foto**, klik **Pilih Foto** lalu pilih berkas.
3. Format yang diterima: **JPG, JPEG, PNG, atau WebP**, ukuran maksimal **10 MB**.
   Unggahan berjalan bertahap (chunk upload); setelah selesai status berkas ditampilkan sebagai
   siap diunggah.
4. Klik **Lampirkan Foto**. Foto muncul di galeri dan linimasa.

Aturan foto:

- Memerlukan izin `field_sales_visit.edit`, kunjungan berada di cabang/perusahaan yang sama,
  serta pengguna adalah pemilik kunjungan atau memiliki `view_all_branches`.
- Kunjungan berstatus `cancelled` tidak dapat menerima foto (422 `field_sales.visit_cancelled`).
- Nama asli, MIME, dan ukuran berkas diambil dari catatan unggahan, bukan dari payload klien.
- Koordinat foto (`lat`, `lng`) bersifat opsional dan harus dalam rentang valid bila diisi.
- Token unggahan hanya dapat dipakai sekali dan harus ber-purpose `field_sales_visit_photo`.

---

## Mode Offline (Android)

Kunjungan Field Sales terdaftar pada antrean offline-first T5C2-PR1 (`#1368`) untuk Android
(iOS belum termasuk). Saat perangkat offline, aksi berikut disimpan terenkripsi di antrean lokal
dan dikirim otomatis ketika kembali online:

| Operasi | Mutasi API | Catatan |
|---|---|---|
| Check-in | `POST /api/field-sales/visits` | Payload pelanggan/prospek, tujuan, catatan, koordinat, dan persetujuan |
| Check-out | `PATCH /api/field-sales/visits/{visit}` | Koordinat check-out, status `completed`, catatan opsional |
| Perbarui catatan | `PATCH /api/field-sales/visits/{visit}` | Hanya `notes`; tersedia lewat **Detail > Ubah Catatan** |
| Lampirkan foto | `POST /api/field-sales/visits/{visit}/photos` | Mutasi final memakai `upload_id` dari chunk upload ber-purpose `field_sales_visit_photo` |

Catatan perilaku:

- **Idempoten.** Setiap mutasi membawa header `Idempotency-Key` (ULID `clientMutationId`). Replay
  dengan kunci dan payload yang sama mengembalikan respons tersimpan tanpa membuat kunjungan/foto
  ganda atau mencatat aktivitas dua kali. Kunci yang sama dengan payload berbeda ditolak 422
  `idempotency.payload_mismatch`.
- **Chunk upload foto.** Berkas tetap diunggah lewat alur chunk upload yang sama untuk memperoleh
  token `upload_id`; antrean hanya menyimpan mutasi final berbasis `upload_id`, bukan berkas biner.
- **Status sinkronisasi.** Indikator header menampilkan status agregat (`pending`, `syncing`,
  `conflict`, `failed`) beserta daftar operasi per kunjungan, kode/galat terakhir, serta aksi
  **Coba lagi** / **Buang**. Badge per baris kunjungan menandai perubahan yang belum tersinkron.
- **Retry & backoff.** Galat jaringan/5xx/429 dijadwalkan ulang dengan backoff eksponensial
  (maksimal 5 menit, maksimal 8 percobaan). Galat validasi/izin 4xx menjadi `failed` dan tidak
  di-retry otomatis; konflik 409 dipertahankan untuk tindakan manual.
- **Batalkan kunjungan** tetap online-only karena bukan bagian dari cakupan antrean ini.

---

## Daftar & Filter

Daftar kunjungan menampilkan kolom kunjungan (tujuan), sales, pelanggan/prospek, waktu check-in,
waktu check-out, dan status. Gunakan tombol **Filter** untuk menyaring:

| Filter | Keterangan |
|---|---|
| Status | Semua status, Direncanakan, Sudah Check-in, Selesai, Dibatalkan |
| Sales | Tampil bila akun memiliki izin `user` |
| Pelanggan | Tampil bila akun memiliki izin `customer` |
| Tanggal Dari / Tanggal Sampai | Berdasarkan tanggal check-in (`YYYY-MM-DD`) |

Daftar selalu dibatasi pada perusahaan aktif dan cabang pengguna. Pengguna dengan
`view_all_branches` dapat memilih cabang lain di dalam perusahaan aktif. Parameter `per_page`
dibatasi 1 sampai 100.

---

## Batas & Keamanan

| Batas | Nilai |
|---|---|
| Satu kunjungan aktif per sales user | 1 |
| Ukuran foto kunjungan | Maksimal 10 MB |
| Format foto | JPG, JPEG, PNG, WebP |
| Rentang lintang / bujur | `-90..90` / `-180..180` |
| Akurasi maksimum | `100000` meter |
| Retensi default | 24 bulan (dapat dikonfigurasi) |

- Semua route memakai ULID publik (`ulid`) sebagai kunci URL; ID numerik tidak dipakai di URL.
- Record milik perusahaan lain ditolak **403** `company.scope_forbidden`; record cabang lain
  dalam perusahaan yang sama ditolak **404**.
- Pelanggan/prospek yang ditautkan harus berada di cabang dan perusahaan yang sama.
- Perubahan status, pembatalan, check-out, dan lampiran foto dicatat pada jejak aktivitas CRM
  dengan cabang dan perusahaan mengikuti kunjungan.

---

## Data Demo

Seeder `DemoFieldSalesSeeder` (dipanggil dari `DatabaseSeeder`) mengisi data realistis agar
alur utama dapat dicoba. Seeder bersifat **idempoten**: menjalankannya ulang tidak menambah baris
dan tidak menghapus data lain.

| Data | Jumlah | Isi |
|---|---|---|
| Kunjungan | 6 | 1 `checked_in`, 3 `completed`, 2 `cancelled` |
| Foto kunjungan | 5 | Metadata foto pada kunjungan aktif/selesai |
| Pelanggan & prospek | Mengikuti data demo | Ditautkan ke pelanggan/prospek cabang yang sama |
| Koordinat | Kota Indonesia | Jakarta, Bandung, Surabaya, Yogyakarta, Semarang, Medan |

Setiap kunjungan memiliki `consent_given_at` dan `retention_until` (24 bulan dari check-in).
Metadata foto disimpan pada path privat `field-sales/visit-photos/` tanpa berkas biner contoh;
halaman detail menampilkan nama berkas, MIME, ukuran, waktu ambil, dan koordinat foto.

### Cara memeriksa data demo

Setelah `migrate:fresh --seed`:

- Buka `/field-sales/visits`; daftar memuat kunjungan dengan status **Sudah Check-in**,
  **Selesai**, dan **Dibatalkan**.
- Buka **Detail** pada kunjungan **Selesai** atau **Sudah Check-in**; galeri foto menampilkan
  metadata foto dan linimasa mencatat check-in, persetujuan, foto, serta check-out.
- Jalankan seeder dua kali (`sail artisan db:seed --class=DemoFieldSalesSeeder`); jumlah baris
  kunjungan dan foto tidak berubah.

---

## Pemecahan Masalah

| Gejala | Kode / Penyebab Umum | Solusi |
|---|---|---|
| Tidak bisa membuka halaman atau API | 403 `permission.denied` | Minta admin memberikan `field_sales_visit` |
| Tombol **Check-in Baru** tidak muncul | Tidak ada `field_sales_visit.create` | Minta admin menambahkan izin |
| Check-in ditolak | 422 `field_sales.consent_required` | Centang persetujuan lokasi |
| Check-in ditolak | 422 `field_sales.visit_already_active` | Check-out atau batalkan kunjungan aktif |
| Koordinat ditolak | 422 `field_sales.invalid_coordinates` | Periksa rentang lintang/bujur dan akurasi |
| Pelanggan/prospek ditolak | 422 `field_sales.customer_branch_mismatch` / `lead_branch_mismatch` | Pilih pelanggan/prospek dari cabang dan perusahaan yang sama |
| Check-out ditolak | 422 `field_sales.visit_not_checked_in` | Hanya kunjungan `checked_in` yang bisa di-check-out |
| Check-out ditolak | 403 `field_sales.visit_not_owner` | Hanya pemilik kunjungan atau pengguna `view_all_branches` |
| Pembatalan/perubahan/foto ditolak | 403 `field_sales.visit_not_owner` | Hanya pemilik kunjungan atau pengguna `view_all_branches` |
| Check-in untuk sales lain ditolak | 422 `field_sales.sales_user_required` | Target harus sales di perusahaan & cabang yang sama; penugasan sales lain memerlukan `view_all_branches` |
| Pembatalan ditolak | 422 `field_sales.cancel_reason_required` | Isi alasan atau catatan pembatalan |
| Data tidak ditemukan | 404 | Kunjungan berada di cabang lain; gunakan akun cabang yang sesuai |
| Akses ditolak | 403 `company.scope_forbidden` | Kunjungan milik perusahaan lain; periksa perusahaan aktif |
| Foto ditolak | 422 `field_sales.visit_cancelled` | Kunjungan dibatalkan tidak dapat menerima foto |
| Foto gagal diunggah | Format/ukuran tidak sesuai atau token kedaluwarsa | Gunakan JPG/JPEG/PNG/WebP maksimal 10 MB dan unggah ulang |
| Lokasi browser gagal diambil | Geolokasi tidak tersedia atau izin browser ditolak | Izinkan lokasi browser atau masukkan koordinat manual |

---

## Panduan Terkait

- [Panduan CRM](./user-guide-crm.md#kunjungan-field-sales) — prospek, peluang, aktivitas, dan kotak masuk omnichannel.
- [Panduan Pelanggan](./user-guide-customer.md) — master pelanggan yang dapat ditautkan ke kunjungan.
