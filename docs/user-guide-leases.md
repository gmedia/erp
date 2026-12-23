# Panduan: Sewa PSAK 116 / IFRS 16

> Panduan ini mencakup halaman **PSAK 116 Leases** (`/leases`): siklus kontrak sewa,
> perhitungan nilai kini dengan metode `arrears` dan `advance` (anuitas dimuka),
> penjabaran mata uang fungsional PSAK 221, pengukuran ulang par. 46(a), serta jurnal
> delta buku ekstensi `TAX` garis lurus otomatis.

## Gambaran Umum

Modul **PSAK 116 Leases** mengelola kontrak sewa sesuai PSAK 116 (sebelumnya PSAK 73) / IFRS 16 untuk
perusahaan pada instalasi on-premise, termasuk perusahaan contoh (`perusahaan.contoh`).
Setiap kontrak menyimpan parameter sewa, akun posting, nilai awal aset hak-guna (ROU),
liabilitas sewa, jadwal amortisasi per periode, dan tautan jurnal multi-buku
(`STATUTORY` dan ekstensi `TAX`).

Halaman `/leases` menyajikan kartu ringkasan, filter status dan waktu pembayaran,
tabel kontrak, dialog pembuatan kontrak dengan pratinjau nilai kini, dialog detail
berisi jadwal amortisasi per periode, serta dialog pengukuran ulang dan penghapusan draf.
Seluruh angka uang, tarif, nilai kini, ROU, dan liabilitas ditampilkan rata kanan dengan
format angka tabular.

## Alur Singkat

1. Buka menu **PSAK 116 Leases** (`/leases`) untuk melihat KPI **Active Contracts**,
   **Total Carrying ROU Asset**, **Total Lease Liability**, serta **Exempt / Draft Contracts**.
2. Saring daftar berdasarkan **Status** (`draft`, `active`, `modified`, `terminated`,
   `completed`) atau **Payment Timing** (`arrears` / `advance`).
3. Klik **New Lease Contract**, pilih cabang dan akun posting, isi nomor kontrak,
   deskripsi aset, tanggal mulai, masa bulan, waktu pembayaran, pembayaran bulanan,
   IBR tahunan, biaya langsung awal, provisi restorasi, jaminan residu, perlakuan buku
   pajak, dan sakelar pengecualian jangka pendek/nilai rendah.
4. Klik **Preview PV** untuk menghitung liabilitas awal, ROU awal, dan jumlah periode
   sebelum menyimpan, lalu klik **Create Lease**.
5. Pada baris kontrak berstatus `draft`, buka menu aksi lalu pilih **Commence** untuk
   memposting jurnal commencement, membuat jadwal amortisasi, dan mengubah status menjadi
   `active`.
6. Pilih **View Schedule** untuk membuka dialog detail: tab **Amortization Schedule**
   menampilkan baris `LeaseSchedule` per periode, tombol **Post Accrual** per periode,
   dan lencana jurnal `STATUTORY`/`TAX` yang tertaut.
7. Untuk kontrak `active`, pilih **Remeasure** untuk membuat versi kontrak baru dan
   memposting selisih liabilitas/ROU.
8. Kontrak `draft` dapat dihapus melalui aksi **Delete**; kontrak non-draf ditolak
   dengan pesan `lease.not_draft`.

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `lease` | Membuka halaman, membaca daftar dan detail kontrak sewa |
| `lease.create` | Membuat kontrak baru dan menjalankan pratinjau nilai kini |
| `lease.edit` | Mengubah kontrak berstatus `draft` |
| `lease.delete` | Menghapus kontrak berstatus `draft` |
| `lease.post` | Menjalankan commencement dan posting akrual periodik |
| `lease.remeasure` | Menjalankan pengukuran ulang kontrak aktif |

Semua endpoint membatasi data pada **perusahaan aktif** dan cabang pengguna. URL publik
kontrak dan jadwal memakai **ULID** (26 karakter), bukan ID numerik. Record milik
perusahaan lain ditolak dengan 403 `company.scope_forbidden`.

---

## Menu & Navigasi

| Menu | URL | Ikon | Fungsi |
|---|---|---|---|
| PSAK 116 Leases | `/leases` | `FileSignature` | KPI, filter, tabel kontrak, dialog buat/detail/pengukuran ulang |

Menu didefinisikan secara modular di `database/seeders/menus/leases.php` dan terdaftar
di peta ikon sidebar (`FileSignature`). Rute `/leases` dimuat secara lazy melalui modul
rute `resources/js/route-modules/modules/leases.tsx`.

---

## Siklus Hidup Kontrak

| Status | Arti | Aksi utama |
|---|---|---|
| `draft` | Kontrak belum diposting; parameter masih dapat diubah | Ubah, hapus, atau **Commence** |
| `active` | Commencement sudah diposting dan jadwal periode tersedia | **Post Accrual** per periode atau **Remeasure** |
| `modified` | Status antara untuk kontrak yang dimodifikasi | Lanjutkan posting sesuai jadwal aktif |
| `terminated` | Kontrak dihentikan | Tidak ada posting baru |
| `completed` | Seluruh periode terjadwal sudah diposting | Riwayat jadwal dan jurnal tetap dapat dilihat |

Aturan transisi:

- Hanya kontrak `draft` yang dapat diubah atau dihapus (`lease.not_draft`).
- **Commence** hanya untuk kontrak `draft` yang tidak dikecualikan; sewa yang dikecualikan
  ditolak dengan `lease.exempt_cannot_capitalize`.
- **Post Accrual** hanya untuk jadwal berstatus `scheduled` pada kontrak `active`; jadwal
  yang sudah diposting ditolak dengan `lease.already_posted`.
- Ketika periode terjadwal terakhir diposting, status kontrak otomatis menjadi `completed`.
- Periode yang terkunci oleh penutupan periode menolak posting dengan `lease.period_locked`.

---

## Perhitungan Nilai Kini: `arrears` vs `advance`

Kalkulator `LeasePresentValueCalculator` memakai BCMath tanpa cast float:

- Tarif bulanan: `r = IBR tahunan / 1200`.
- Faktor diskonto: `(1 + r)^t` pada skala 12 desimal.
- Mode **`arrears`**: pembayaran bulanan didiskon dengan `(1 + r)^t` untuk periode
  `t = 1..N`; jaminan residu ditambahkan pada pembayaran periode terakhir dan didiskon
  dengan `(1 + r)^N`.
- Mode **`advance`** (*annuity due*): pembayaran bulanan didiskon dengan
  `(1 + r)^(t - 1)` karena dibayar di awal periode; jaminan residu tetap jatuh tempo di
  akhir periode `N` sehingga didiskon dengan `(1 + r)^N`.
- Jatuh tempo: mode `arrears` memakai tanggal mulai + `t` bulan; mode `advance` memakai
  tanggal mulai + `(t - 1)` bulan.
- Biaya langsung awal (*initial direct cost*) dan provisi restorasi menambah nilai awal
  ROU tanpa menambah liabilitas sewa (PSAK 116 par. 24).
- ROU disusutkan garis lurus hingga nol selama masa sewa; periode terakhir menyerap sisa
  pembulatan sehingga nilai buku ROU akhir tepat `0,00`.
- Liabilitas awal adalah nilai kini pembayaran sewa; setiap periode memisahkan pembayaran
  menjadi bunga dan pokok hingga saldo liabilitas berakhir `0,00`.

Pratinjau nilai kini dapat dijalankan dari dialog **New Lease Contract** melalui tombol
**Preview PV** (`POST /api/leases/preview`) tanpa menyimpan kontrak.

---

## Mata Uang Fungsional & PSAK 221

Setiap kontrak menyimpan nilai dalam **mata uang kontrak** dan **mata uang fungsional**:

- **Liabilitas sewa adalah item moneter**: nilai fungsional awal dihitung dengan kurs
  commencement (`exchange_rate`), dan pada saat penyelesaian periodik dapat dijabarkan
  ulang memakai kurs penyelesaian (`settlement_exchange_rate`). Selisih kurs atas pokok
  diakui melalui akun laba/rugi kurs (`fx_gain_loss_account_id` atau `fx_account_id`).
- **Aset hak-guna (ROU) adalah item non-moneter**: dijabarkan **sekali** pada kurs
  commencement, lalu disusutkan garis lurus memakai nilai fungsional historis tersebut.
  Penyusutan ROU tidak mengikuti perubahan kurs penyelesaian.
- Bunga periodik mengikuti kurs penyelesaian bila diberikan; bila tidak, memakai kurs
  tercatat kontrak. Pembulatan 0,01 diserap baris FX agar jurnal selalu seimbang.

Dengan aturan ini, perubahan kurs hanya memengaruhi liabilitas moneter dan laba/rugi kurs,
sedangkan beban penyusutan ROU tetap pada kurs historis commencement.

---

## Pengukuran Ulang & Batas Par. 46(a)

Pengukuran ulang (`POST /api/leases/{lease}/remeasure`) menerima:

| Field | Keterangan |
|---|---|
| `new_monthly_payment_amount` | Pembayaran bulanan baru |
| `new_annual_ibr_percent` | IBR tahunan baru |
| `new_term_months` | Masa sewa baru (minimal 1 bulan) |
| `remeasurement_date` | Tanggal pengukuran ulang |
| `exchange_rate` | Kurs baru opsional; kosong berarti mempertahankan kurs kontrak |

Perilaku:

1. Periode terjadwal yang tersisa ditandai `superseded`; dibuat jadwal baru dengan
   `contract_version` bertambah dan status `scheduled`.
2. Selisih nilai kini liabilitas terhadap liabilitas berjalan dihitung pada mata uang
   fungsional.
3. **Kenaikan liabilitas**: ROU didebit, liabilitas dikredit sebesar selisih.
4. **Penurunan liabilitas (par. 46(a))**: liabilitas didebit, ROU dikredit hanya sampai
   nilai buku ROU berjalan; bila penurunan melebihi nilai buku ROU, ROU dibatasi hingga
   `0,00` dan sisanya diakui sebagai **keuntungan P&L** pada akun beban penyusutan (atau
   beban bunga bila akun penyusutan tidak tersedia).
5. Seluruh delta dicerminkan ke buku `TAX` bila buku ekstensi aktif dan perlakuan buku
   pajak adalah garis lurus operasi.

---

## Jurnal Multi-Buku & Delta `TAX` Garis Lurus

Posting menghasilkan jurnal `STATUTORY` dan, bila memenuhi syarat, jurnal delta
`TAX` ekstensi:

- Syarat buku `TAX`: `tax_book_treatment = operating_straight_line`,
  `fiscal_rent_expense_account_id` terisi, dan buku `TAX` berstatus `ledger_mode = extension`
  serta `is_active = true` untuk perusahaan aktif.
- Jurnal `TAX` memakai prefiks nomor `TAX-JV-` dan dicatat pada pivot
  `lease_schedule_journals` dengan `book_code = TAX` serta tahap `commencement`,
  `periodic_accrual`, atau `remeasurement`.
- **Commencement**: jurnal `TAX` adalah cermin dari jurnal `STATUTORY` sehingga gabungan
  kedua buku menihilkan ROU, liabilitas, kliring sewa, dan provisi restorasi.
- **Akrual periodik**: jurnal `TAX` mencerminkan bunga, pokok, penyusutan ROU, dan akumulasi
  penyusutan, tetapi **tidak** menyentuh akun kliring sewa; sebagai gantinya jurnal `TAX`
  mendebit beban sewa fiskal dan mengkredit kliring sewa sebesar pembayaran fungsional.
  Gabungan `STATUTORY + TAX` tepat menjadi beban sewa garis lurus:
  `Dr Beban Sewa Fiskal / Cr Kliring Sewa`.
- **Pengukuran ulang**: jurnal `TAX` mencerminkan delta ROU/liabilitas/laba agar gabungan
  kedua buku tetap menihilkan ROU dan liabilitas sewa.

Bila buku `TAX` tidak aktif atau akun beban sewa fiskal belum diatur, hanya jurnal
`STATUTORY` yang dibuat.

---

## Dialog Detail & Jadwal Amortisasi

Dialog **Lease Contract Detail** menampilkan ringkasan ketentuan kontrak dan dua tab:

- **Amortization Schedule**: baris per periode berisi `Opening Liability`, `Payment`,
  `Interest`, `Principal`, `Closing Liability`, `ROU Depreciation`, `Closing ROU NBV`,
  status jadwal (`scheduled`, `posted`, `superseded`), lencana jurnal `STATUTORY`/`TAX`
  yang tertaut, serta tombol **Post Accrual** untuk periode `scheduled`.
- **Journal Entries**: seluruh jurnal kontrak per buku dan tahap (`commencement`,
  `periodic_accrual`, `remeasurement`) beserta nomor dan status jurnal.

Tombol **Post Accrual** memanggil
`POST /api/leases/{lease}/schedules/{schedule}/post` dengan ULID kontrak dan ULID jadwal.
Setelah berhasil, daftar kontrak dan dialog detail dimuat ulang.

---

## Data Demo

Seeder demo dan menu modular mengikuti konvensi on-premise: tidak ada nama brand, domain,
atau tenant yang di-hardcode. Menu `PSAK 116 Leases` menggunakan ikon `FileSignature` dan
izin `lease*` dari `database/seeders/permissions/leases.php`. Perusahaan dapat mengganti
nama tampilan melalui berkas terjemahan modul `lang/{en,id}/leases.json` tanpa mengubah
kode.

---

## Pesan Kesalahan Umum

| Kode | HTTP | Penyebab dan tindakan |
|---|---|---|
| `lease.not_draft` | 422 | Kontrak sudah bukan draf; muat ulang daftar sebelum mengubah atau menghapus |
| `lease.already_posted` | 422 | Periode jadwal sudah diposting; tidak dapat diposting ulang |
| `lease.invalid_status_transition` | 422 | Status kontrak/jadwal tidak mengizinkan aksi tersebut |
| `lease.exempt_cannot_capitalize` | 422 | Sewa bertanda pengecualian tidak dapat di-commence |
| `lease.period_locked` | 422 | Periode fiskal terkunci; buka kembali periode atau gunakan tanggal lain |
| `permission.denied` | 403 | Pengguna tidak memiliki izin `lease` terkait |
| `company.scope_forbidden` | 403 | Record berasal dari perusahaan lain |

Rincian lengkap kode galat ada di `docs/api-error-codes.md`.

---

## Pertanyaan Umum (FAQ)

**Mengapa nilai kini berbeda antara `arrears` dan `advance`?**
Pada `advance` (anuitas dimuka), pembayaran pertama terjadi di tanggal commencement
sehingga didiskon dengan `(1 + r)^0 = 1`; pada `arrears`, pembayaran pertama didiskon
satu bulan penuh dengan `(1 + r)^1`. Jaminan residu selalu didiskon pada akhir periode `N`.

**Mengapa penyusutan ROU tidak berubah saat kurs penyelesaian berubah?**
ROU adalah aset non-moneter menurut PSAK 221. Nilainya dijabarkan sekali pada kurs
commencement dan disusutkan dari nilai fungsional historis. Perubahan kurs hanya
memengaruhi liabilitas moneter dan pengakuan laba/rugi kurs.

**Bagaimana bila penurunan liabilitas hasil pengukuran ulang lebih besar dari nilai buku ROU?**
Sesuai par. 46(a), ROU dikurangi maksimal sampai `0,00`; kelebihan penurunan diakui
sebagai keuntungan P&L. ROU tidak pernah menjadi negatif.

**Kapan jurnal `TAX` ekstensi dibuat?**
Hanya saat perlakuan buku pajak `operating_straight_line`, akun beban sewa fiskal terisi,
dan buku `TAX` ekstensi aktif. Jurnal `TAX` memakai prefiks `TAX-JV-` dan membuat gabungan
`STATUTORY + TAX` menjadi beban sewa garis lurus.

**Mengapa URL memakai ULID?**
Kontrak dan jadwal adalah entitas publik; URL API dan tautan memakai ULID 26 karakter
sehingga ID numerik internal tidak pernah muncul di path.

Panduan terkait: [Aset](user-guide-assets.md),
[Laporan Keuangan](user-guide-financial-reports.md), dan
[Multi-Mata Uang](user-guide-multi-currency.md).
