# Panduan: Peringatan Anomali Keuangan

> Panduan ini mencakup halaman **Peringatan Anomali Keuangan** (Proactive Financial Anomaly Guard):
> empat aturan deteksi statutori, pemindaian proaktif, peninjauan bukti, dan alur penyelesaian
> temuan pada buku `STATUTORY`.

## Gambaran Umum

Halaman **Peringatan Anomali Keuangan** (`/anomaly-alerts`) menampilkan temuan anomali keuangan
deterministik dari buku `STATUTORY` tanpa model bahasa. Sistem memeriksa empat aturan utama:
tagihan pemasok ganda, jurnal manual di luar jam kerja, lonjakan harga satuan, dan pembayaran
terpecah di bawah ambang. Setiap temuan menyimpan kode aturan, tingkat keparahan, status workflow,
referensi subjek, ringkasan, bukti skalar, dan jejak audit penyelesaian.

Pemindaian dapat dijalankan manual dari halaman atau otomatis harian oleh scheduler. Seluruh data
dibatasi pada perusahaan aktif dan cabang pengguna. URL publik peringatan memakai **ULID**, bukan
ID numerik.

## Alur Singkat

1. Buka menu **Peringatan Anomali Keuangan** untuk melihat kartu ringkasan dan daftar temuan.
2. Saring daftar berdasarkan **Status**, **Tingkat**, atau **Aturan**; klik **Atur ulang filter**
   untuk kembali ke seluruh temuan.
3. Isi **Jendela hari** (1–90 hari) lalu klik **Jalankan Pemindaian** untuk memeriksa data terbaru.
4. Pantau notifikasi ringkasan jumlah aturan, temuan baru, dan temuan terbuka setelah pemindaian.
5. Buka menu aksi baris lalu pilih **View** untuk melihat detail, bukti, dan jejak audit.
6. Pada dialog detail, pilih **Status penyelesaian** (`Diketahui`, `Diselesaikan`, atau
   `Diabaikan`) dan isi **Catatan penyelesaian** minimal 3 karakter.
7. Klik **Simpan Penyelesaian**; status dan jejak audit diperbarui dan kartu ringkasan dihitung ulang.

---

## Akses & Izin

| Izin | Fungsi |
|---|---|
| `anomaly_alert` | Membuka halaman dan membaca daftar serta detail peringatan |
| `anomaly_alert.view` | Melihat peringatan anomali keuangan |
| `anomaly_alert.scan` | Menjalankan pemindaian anomali dari halaman |
| `anomaly_alert.resolve` | Mengubah status dan mencatat penyelesaian peringatan |

Semua endpoint membatasi data pada **perusahaan aktif** dan cabang pengguna. Record milik perusahaan
lain ditolak dengan 403 `company.scope_forbidden`, sedangkan record cabang lain menghasilkan 404.
Peringatan tanpa cabang (`branch_id = null`) hanya terlihat oleh pengguna dengan akses seluruh cabang.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| Peringatan Anomali Keuangan | `/anomaly-alerts` | Ringkasan KPI, filter, pemindaian, daftar temuan, dan dialog penyelesaian |

Halaman menampilkan empat kartu ringkasan: **Terbuka**, **Tinggi / Kritis**, **Diketahui**, dan
**Diselesaikan**. Angka ringkasan memakai format tabular agar mudah dibandingkan.

---

## Aturan Deteksi

| Kode aturan | Tingkat | Dasar deteksi |
|---|---|---|
| `DUPLICATE_SUPPLIER_BILL` | Tinggi | Tagihan pemasok aktif dalam 7 hari dengan nomor invoice atau nominal yang sama |
| `OFF_HOURS_MANUAL_JOURNAL` | Sedang | Jurnal manual diposting di luar jam kerja WIB (sebelum 06.00 atau mulai 22.00) atau akhir pekan di atas ambang material |
| `UNIT_PRICE_SPIKE` | Tinggi | Harga satuan ternormalisasi FX minimal 1,5x rata-rata historis dengan sedikitnya 3 baris riwayat |
| `SPLIT_PAYMENT_THRESHOLD` | Kritis | Beberapa pembayaran AP pada hari yang sama untuk pemasok yang sama, masing-masing di bawah ambang, namun total harian mencapai ambang |

Jurnal dengan tipe `opening`, `closing`, atau `system`, serta jurnal cutover `OB-` / `CUTOVER-OB-`
selalu dikecualikan. Seluruh metrik bukti berupa skalar tanpa data pribadi atau rahasia.

Ambang bawaan:

| Konfigurasi | Nilai bawaan | Keterangan |
|---|---|---|
| `anomaly_guard.off_hours_threshold_base` | `10000000` | Total debit minimum jurnal manual agar dinilai material |
| `anomaly_guard.unit_price_spike_ratio` | `1.50` | Rasio harga satuan terhadap rata-rata historis |
| `anomaly_guard.split_payment_threshold_base` | `50000000` | Ambang total harian pembayaran terpecah |

Nilai konfigurasi yang tidak valid otomatis kembali ke nilai bawaan.

---

## Tahapan & Status

| Status | Arti |
|---|---|
| `open` | Temuan baru dan belum ditindaklanjuti |
| `acknowledged` | Temuan sudah diketahui dan sedang diverifikasi |
| `resolved` | Temuan sudah diverifikasi dan ditutup dengan tindak lanjut |
| `dismissed` | Temuan diabaikan dengan alasan yang dicatat |

Status `acknowledged`, `resolved`, dan `dismissed` memerlukan **catatan penyelesaian**. Peringatan
yang sudah berstatus `resolved` atau `dismissed` bersifat final: formulir penyelesaian dinonaktifkan
dan permintaan baru ditolak dengan 422 `anomaly_alert.already_closed`.

---

## Pemindaian Proaktif

Tombol **Jalankan Pemindaian** memanggil `POST /api/anomaly-alerts/scan` dengan parameter
`lookback_days` (1–90 hari, bawaan 30 hari). Respons memuat `scanned_rules`, `created_count`, dan
`open_count` yang ditampilkan pada notifikasi ringkasan.

Pemindaian bersifat **idempoten**: kunci unik `(company_id, rule_code, subject_type, subject_id)`
mencegah temuan ganda, dan peringatan yang sudah selesai atau diabaikan tidak pernah dibuka kembali.
Di luar halaman, perintah `anomaly-guard:scan` dijadwalkan harian pukul 05.30 dan memancarkan event
domain `financial_anomaly.detected` setelah transaksi berhasil.

---

## Detail, Bukti, dan Penyelesaian

Dialog detail menampilkan:

- **Aturan** beserta kode aturan, **Tingkat**, **Status**, dan **Buku** (`STATUTORY`).
- **Referensi subjek** dan tipe subjek, misalnya `supplier_bill`, `journal_entry`, `supplier_bill_item`,
  atau `ap_payment`.
- **Terdeteksi pada** dalam format tanggal dan waktu regional.
- Tabel **Bukti** berisi pasangan kolom dan nilai skalar dari `evidence_json`.
- **Jejak audit penyelesaian**: waktu, pengguna, dan catatan penyelesaian.
- Formulir **Penyelesaian** yang hanya aktif bagi pengguna dengan izin `anomaly_alert.resolve`.

Catatan penyelesaian wajib diisi 3–500 karakter. Setelah disimpan, halaman memuat ulang daftar dan
kartu ringkasan sehingga status terbaru langsung terlihat.

---

## Data Demo

`DemoFinancialAnomalyAlertsSeeder` dipanggil oleh `DatabaseSeeder` dan bersifat idempoten. Seeder
menyusun empat temuan `STATUTORY` pada perusahaan utama dan cabang pusat yang mencakup keempat aturan
serta seluruh tahap workflow (`open`, `acknowledged`, `resolved`, dan `dismissed`).

Seeder hanya membaca tagihan pemasok, jurnal, dan pembayaran AP yang sudah ada. Tidak ada mutasi ke
buku besar maupun subledger sehingga invarian data demo tetap terjaga. Menjalankan seeder kembali
mengembalikan status keempat temuan ke kondisi awal tanpa menambah baris baru.

---

## Pesan Kesalahan Umum

| Kode | HTTP | Penyebab dan tindakan |
|---|---|---|
| `anomaly_alert.already_closed` | 422 | Peringatan sudah diselesaikan atau diabaikan; muat ulang daftar untuk melihat status terbaru |
| `permission.denied` | 403 | Pengguna tidak memiliki izin `anomaly_alert`, `anomaly_alert.scan`, atau `anomaly_alert.resolve` |
| `company.scope_forbidden` | 403 | Record berasal dari perusahaan lain |

Rincian lengkap kode galat ada di `docs/api-error-codes.md`.

---

## Pertanyaan Umum (FAQ)

**Apakah pemindaian membuat jurnal atau mengubah tagihan?**
Tidak. Pemindaian hanya membaca data dan menulis peringatan pada tabel `financial_anomaly_alerts`.

**Mengapa tombol Jalankan Pemindaian tidak muncul?**
Pastikan pengguna memiliki izin `anomaly_alert.scan`. Tombol disembunyikan bila izin tersebut tidak
dimiliki.

**Mengapa formulir penyelesaian tidak aktif?**
Formulir dinonaktifkan bila peringatan sudah `resolved` atau `dismissed`, atau bila pengguna tidak
memiliki izin `anomaly_alert.resolve`.

**Apakah URL peringatan memakai ID numerik?**
Tidak. URL publik memakai **ULID** pada `POST /api/anomaly-alerts/{financialAnomalyAlert}/resolve`.

Panduan terkait: [Utang Usaha](user-guide-accounts-payable.md) dan
[Laporan Keuangan](user-guide-financial-reports.md).
