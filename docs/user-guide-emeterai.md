# Panduan: e-Meterai

> Panduan ini mencakup halaman **e-Meterai** (Track 7B2): pemeteraian dokumen elektronik
> menurut UU Bea Meterai No. 10/2020, unggah PDF sumber per potongan, konfigurasi konektor
> fail-closed, tautan jurnal statutori opsional, dan pembatalan meterai.

## Gambaran Umum

Modul **e-Meterai** (`/emeterai`) mencatat pemeteraian dokumen elektronik seperti faktur pelanggan,
pesanan pembelian, pesanan penjualan, dan penerimaan piutang. Sistem menyimpan jejak setiap meterai
(`draft`, `stamped`, `failed`, `voided`) beserta nomor seri, nominal IDR, bea meterai, dan tautan
jurnal statutori bila diaktifkan.

Konektor penyedia e-Meterai bersifat **fail-closed**: driver bawaan `disabled` dan `is_active = false`
sehingga tidak ada panggilan berbayar sebelum admin mengonfigurasi endpoint HTTPS, kredensial, dan
akun secara sengaja. PDF sumber dan PDF hasil meterai melewati validasi keamanan sebelum disimpan di
disk privat.

## Alur Singkat

1. Buka menu **e-Meterai** lalu pilih tab **Dokumen Memenuhi Syarat**.
2. Klik **Gunakan untuk Meterai** pada dokumen yang akan dimeteraikan, atau klik **Tambah** pada tab **Meterai Dokumen**.
3. Pilih dokumen pada daftar **Dokumen memenuhi syarat**, lalu unggah **PDF Sumber** (maksimal 10 MB).
4. Klik **Meteraikan Dokumen**; hanya token unggahan yang dikirim ke API.
5. Pantau status pada tab **Meterai Dokumen** (`draft`, `stamped`, `failed`, atau `voided`).
6. Unduh PDF bermeterai lewat aksi **Unduh PDF** pada baris berstatus `stamped`.
7. Bila perlu, klik **Batalkan** dan isi alasan pembatalan yang wajib diisi.
8. Atur konektor dan ambang pada tab **Konfigurasi Konektor** sebelum mengaktifkannya.

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `emeterai` | Membuka halaman, melihat daftar meterai, dokumen memenuhi syarat, konfigurasi, dan mengunduh PDF |
| `emeterai.manage` | Mengubah konfigurasi konektor dan ambang bea meterai |
| `emeterai.stamp` | Meminta pemeteraian dokumen baru |
| `emeterai.void` | Membatalkan meterai berstatus `stamped` dengan alasan wajib |

Semua endpoint membatasi data pada **perusahaan aktif** dan cabang pengguna. URL publik meterai
memakai **ULID**, bukan ID numerik. Record milik perusahaan lain ditolak dengan 403
`company.scope_forbidden`, sedangkan record cabang lain menghasilkan 404.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| e-Meterai | `/emeterai` | Daftar meterai dokumen, dokumen memenuhi syarat, dan konfigurasi konektor |

Halaman memiliki tiga tab:

- **Meterai Dokumen** — jejak meterai lengkap dengan nominal, bea meterai, dasar wajib/sukarela,
  status, nomor seri, alasan pembatalan, dan aksi unduh/batalkan.
- **Dokumen Memenuhi Syarat** — dokumen belum bermeterai yang dapat dipilih satu klik ke dialog
  pemeteraian.
- **Konfigurasi Konektor** — pengaturan driver, endpoint, kredensial, ambang, bea meterai, akun
  prabayar/beban, dan opsi jurnal statutori.

---

## Dasar Hukum & Ambang Wajib Meterai

Sesuai **UU Bea Meterai No. 10/2020 Pasal 3(2)(g)**, dokumen dengan nominal **di atas Rp5.000.000**
wajib dibubuhi meterai. Perbandingan bersifat **strict greater than**: nominal tepat Rp5.000.000
belum wajib, sedangkan Rp5.000.001 wajib.

- Nominal dihitung dalam IDR dengan mengalikan `grand_total` dan `exchange_rate` untuk dokumen valas.
- Ambang dapat diubah pada konfigurasi (`threshold_amount_idr`); nilai bawaan `5000000.0000`.
- Bea meterai bawaan `10000.0000` (`stamp_duty_amount_idr`).
- Pemeteraian **sukarela** di bawah ambang tetap diizinkan dan ditandai lencana **Sukarela**.
- Dokumen di atas ambang ditandai lencana **Wajib UU 10/2020**.

Jenis dokumen yang dapat dimeteraikan: **Faktur Pelanggan** (`customer_invoice`), **Pesanan Pembelian**
(`purchase_order`), **Pesanan Penjualan** (`sales_order`), dan **Penerimaan Piutang** (`ar_receipt`).
Dokumen yang sudah memiliki meterai berstatus `draft` atau `stamped` tidak muncul lagi di daftar
dokumen memenuhi syarat.

---

## Unggah PDF per Potongan

Berkas PDF sumber tidak dikirim melalui form multipart biasa. Komponen unggah memakai alur **chunk
upload**:

1. Klien mendaftarkan unggahan ke `POST /api/uploads` dengan purpose `emeterai_source_pdf`.
2. Berkas dikirim per potongan 1 MB ke `PUT /api/uploads/{id}/chunks/{n}`.
3. Klien memanggil `POST /api/uploads/{id}/complete` untuk memperoleh token `upload_id`.
4. Form pemeteraian hanya mengirim `stampable_type`, `stampable_id`, dan `upload_id`.

Ketentuan berkas:

- Hanya PDF (`application/pdf`) dengan ukuran maksimal **10 MB**.
- Berkas disimpan di disk privat tanpa URL publik.
- Sanitizer memeriksa struktur `%PDF-` dan `%%EOF`, batas ukuran, serta menolak token berbahaya
  seperti `/JavaScript`, `/JS`, `/OpenAction`, `/Launch`, `/EmbeddedFile`, `/XFA`, dan `/Encrypt`.
- PDF sumber yang tidak lolos validasi ditolak dengan 422 `emeterai.unsafe_pdf_content`.

---

## Konfigurasi Konektor Fail-Closed

Tab **Konfigurasi Konektor** menyimpan satu konfigurasi per perusahaan:

| Field | Keterangan |
|---|---|
| `driver` | `disabled` (bawaan) atau `generic_https` |
| `is_active` | Sakelar aktif konektor; tetap nonaktif sampai diaktifkan eksplisit |
| `endpoint_url` | URL HTTPS penyedia; wajib saat driver `generic_https` dan konektor aktif |
| `client_id` | Identitas klien opsional, dikirim sebagai header `X-Client-Id` |
| `api_key` | Kredensial **hanya tulis**; API hanya mengembalikan indikator `has_api_key` |
| `threshold_amount_idr` | Ambang wajib meterai dalam IDR |
| `stamp_duty_amount_idr` | Nilai bea meterai per dokumen |
| `auto_post_journal` | Mengaktifkan posting jurnal statutori otomatis |
| `prepaid_account_id` | Akun prabayar (akun daun aktif) untuk kredit jurnal bea meterai |
| `expense_account_id` | Akun beban (akun daun aktif) untuk debit jurnal bea meterai |

Pengamanan endpoint:

- Hanya skema **HTTPS** port 443 (tanpa kredensial di URL, tanpa redirect).
- Host di-resolve dan seluruh alamat IP diperiksa terhadap daftar tolak jaringan privat, loopback,
  link-local, metadata cloud, multicast, dan rentang dokumentasi sebelum panggilan keluar.
- Bila driver `generic_https` dan `is_active = true` tanpa `endpoint_url`, penyimpanan ditolak
  dengan 422 `emeterai.endpoint_missing`.
- Kunci API tersimpan terenkripsi dan tidak pernah muncul pada respons API maupun log.

Saat konektor nonaktif atau belum dikonfigurasi, permintaan pemeteraian ditolak dengan 422
`emeterai.connector_disabled` tanpa memanggil penyedia.

---

## Tahapan & Status Meterai

| Status | Arti |
|---|---|
| `draft` | Jejak dibuat dan PDF sumber tervalidasi; permintaan ke gateway sedang diproses |
| `stamped` | Gateway mengembalikan nomor seri dan PDF bermeterai; nomor seri tersimpan |
| `failed` | Panggilan gateway gagal atau respons tidak valid; kode respons dan pesan galat tersimpan |
| `voided` | Meterai dibatalkan dengan alasan wajib; jurnal statutori dibalik bila ada |

Status akuntansi (`accounting_status`) terpisah dari status meterai: `not_applicable`, `posted`,
`pending_period_review`, atau `reversed`.

---

## Pembatalan (Void)

Pembatalan hanya tersedia untuk meterai berstatus **`stamped`** dan memerlukan izin `emeterai.void`.

1. Pada tab **Meterai Dokumen**, buka menu aksi baris lalu pilih **Batalkan**.
2. Isi **Alasan pembatalan** (wajib, maksimal 255 karakter).
3. Klik **Batalkan Meterai**. Status berubah menjadi `voided`, `voided_at` dan `void_reason` tercatat.

Bila meterai memiliki tautan jurnal statutori tahap `stamped`, sistem membuat jurnal pembalik
(`void_reversal`) di buku `STATUTORY` dan menandai status akuntansi `reversed`. Jurnal asli tidak
pernah dihapus. Meterai berstatus `draft`, `failed`, atau `voided` tidak dapat dibatalkan dan ditolak
dengan 422 `emeterai.invalid_status`.

---

## Jurnal Statutori Opsional

Jurnal statutori hanya dibuat bila `auto_post_journal = true` dan konektor aktif:

- Sebelum panggilan berbayar, sistem memvalidasi bahwa akun prabayar dan beban adalah akun daun aktif
  serta periode fiskal dokumen masih terbuka. Bila tidak, permintaan ditolak lebih awal agar kuota
  meterai tidak terbuang (`emeterai.account_not_configured` atau `emeterai.period_closed`).
- Setelah nomor seri terbit, jurnal diposting: **Dr Beban Bea Meterai / Cr Prabayar e-Meterai**.
- Tautan jurnal disimpan di tabel `document_stamp_journals` dengan `book_code = STATUTORY` dan tahap
  `stamped` atau `void_reversal`; tidak ada kolom FK jurnal tunggal di dokumen meterai.
- Bila periode fiskal ditutup tepat setelah nomor seri terbit, meterai tetap tersimpan dengan status
  akuntansi `pending_period_review` agar meterai berbayar tidak hilang.

Tanpa `auto_post_journal`, meterai tetap dicatat dengan status akuntansi `not_applicable` dan tidak
mempengaruhi buku besar.

---

## Data Demo

`DemoEmeteraiSeeder` dipanggil oleh `DatabaseSeeder` dan bersifat idempoten:

- Konfigurasi konektor perusahaan utama dibuat nonaktif (`disabled`, `is_active = false`,
  `auto_post_journal = false`) dengan ambang `5000000.0000` dan bea meterai `10000.0000`.
- Empat jejak meterai ditempelkan pada dokumen yang sudah ada: `draft`, `stamped` (nomor seri
  `SN-EMTR-2026-000184`), `failed`, dan `voided` (nomor seri `SN-EMTR-2026-000157`).
- Tidak ada faktur, tagihan, pesanan, atau jurnal baru yang dibuat sehingga invarian data demo tetap
  terjaga. Berkas PDF kecil ditulis ke disk privat hanya bila belum ada.

---

## Pesan Kesalahan Umum

| Kode | HTTP | Penyebab dan tindakan |
|---|---|---|
| `emeterai.connector_disabled` | 422 | Konektor nonaktif atau belum dikonfigurasi; aktifkan dan isi endpoint lebih dulu |
| `emeterai.endpoint_missing` | 422 | Driver `generic_https` aktif tanpa `endpoint_url` |
| `emeterai.unsafe_pdf_content` | 422 | PDF gagal validasi keamanan atau terlalu besar; gunakan PDF bersih maksimal 10 MB |
| `emeterai.document_ineligible` | 422 | Dokumen tidak memenuhi syarat, sudah bermeterai, atau tipe tidak didukung |
| `emeterai.branch_required` | 422 | Dokumen tidak memiliki cabang yang dapat ditentukan |
| `emeterai.account_not_configured` | 422 | Akun prabayar/beban belum diatur atau bukan akun daun aktif |
| `emeterai.period_closed` | 422 | Periode fiskal tanggal dokumen sudah ditutup |
| `emeterai.invalid_status` | 422 | Aksi tidak diizinkan untuk status meterai saat ini |
| `emeterai.gateway_error` | 502 | Permintaan ke gateway gagal atau respons tidak valid |
| `emeterai.stamped_pdf_missing` | 404 | Berkas PDF bermeterai tidak ditemukan di disk privat |
| `emeterai.idempotency_conflict` | 422 | Kunci idempotensi sudah dipakai perusahaan lain |

Rincian lengkap kode galat ada di `docs/api-error-codes.md`.

---

## Pertanyaan Umum (FAQ)

**Apakah dokumen di bawah Rp5.000.000 boleh dimeteraikan?**
Boleh. Pemeteraian bersifat sukarela dan ditandai lencana **Sukarela**; sistem tetap mencatat bea
meterai sesuai konfigurasi.

**Mengapa tombol Meteraikan Dokumen tidak aktif?**
Pastikan dokumen sudah dipilih dan unggahan PDF selesai sampai memperoleh token unggahan. Pastikan
juga Anda memiliki izin `emeterai.stamp` dan konektor sudah diaktifkan.

**Apakah kunci API bisa dibaca kembali?**
Tidak. Kunci API bersifat hanya tulis; halaman hanya menampilkan indikator apakah kunci sudah
tersimpan. Masukkan kunci baru untuk menggantinya.

**Apakah PDF sumber disimpan publik?**
Tidak. PDF sumber dan hasil meterai disimpan di disk privat dan hanya dapat diunduh melalui endpoint
terautentikasi.

Panduan terkait: [Faktur Pelanggan](user-guide-accounts-receivable.md),
[Pesanan Pembelian](user-guide-purchase-orders.md),
[Pesanan Penjualan](user-guide-sales-o2c.md), dan
[Pajak & Coretax](user-guide-tax-coretax.md).
