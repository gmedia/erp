# Panduan: Aturan Otomasi BPA (Visual BPA Rules)

## Gambaran Umum

Visual BPA Rules (`/bpa-rules`) memungkinkan tim menyusun otomasi berbasis peristiwa domain tanpa menulis kode. Setiap aturan menggabungkan tiga bagian:

1. **Peristiwa domain** (`event_name`) yang memicu evaluasi asinkron, misalnya `supplier_bill.confirmed` atau `stock.below_reorder`.
2. **Kondisi visual** dalam bentuk pohon logika `ALL` (semua kondisi harus cocok) atau `ANY` (minimal satu kondisi cocok).
3. **Aksi aman** terbatas yang dijalankan setelah kondisi cocok, misalnya notifikasi dalam aplikasi, email, webhook terdaftar, atau catatan tindak lanjut.

Aturan dievaluasi oleh pekerja antrean setelah transaksi bisnis selesai (`ErpDomainEvent`), diurutkan berdasarkan `priority` terkecil lalu `id` terkecil. Visual BPA tidak pernah memposting jurnal, tidak membuat dokumen keuangan baru, dan tidak mengeksekusi kode bebas.

## Akses & Izin

| Izin                 | Kegunaan                                      |
| -------------------- | --------------------------------------------- |
| `bpa_rule`           | Melihat daftar aturan, katalog, dry-run, dan riwayat eksekusi |
| `bpa_rule.create`    | Membuat aturan baru                           |
| `bpa_rule.edit`      | Mengubah aturan yang sudah ada                |
| `bpa_rule.delete`    | Menghapus aturan beserta riwayat eksekusinya  |

Menu **BPA Rules** tampil di sidebar bila Anda memiliki izin `bpa_rule`. Data aturan selalu terbatas pada **perusahaan aktif** dan, bila akun Anda terikat satu cabang, pada cabang tersebut. Aturan tanpa cakupan cabang (`branch_id` kosong) berlaku untuk seluruh cabang perusahaan. Kuota maksimal **25 aturan aktif per `(company_id, event_name)`** ditegakkan saat menyimpan aturan; aturan nonaktif tidak dihitung ke kuota.

## Peristiwa Domain yang Didukung

| Peristiwa                           | Kapan dipancarkan                                                     |
| ----------------------------------- | --------------------------------------------------------------------- |
| `sales_order.confirmed`             | Pesanan penjualan berubah menjadi terkonfirmasi                       |
| `delivery_order.dispatched`         | Surat jalan dikirim ke pelanggan                                      |
| `customer_invoice.posted`           | Faktur pelanggan diposting ke buku besar                              |
| `customer_invoice.paid`             | Faktur pelanggan menerima pembayaran                                  |
| `subscription.invoiced`             | Langganan pelanggan menghasilkan tagihan                              |
| `production_order.completed`        | Perintah produksi selesai                                            |
| `project.milestone_billed`          | Tonggak proyek ditagihkan                                             |
| `intercompany.posted`               | Transaksi antarperusahaan diposting                                   |
| `supplier_bill.confirmed`           | Tagihan pemasok terkonfirmasi dan terhubung ke jurnal                 |
| `purchase_order.approved`           | Pesanan pembelian disetujui                                           |
| `stock.below_reorder`               | Stok tersedia turun di bawah titik pesan ulang                        |
| `supplier_bill.match_exception`     | Pencocokan 3-way match menemukan selisih                              |
| `financial_anomaly.detected`        | Pemeriksaan anomali keuangan menemukan indikasi tidak wajar           |

Event `webhook.ping` dan event di luar daftar ditolak dengan `422` dan kode galat `bpa.unknown_event`. Nama field yang tersedia per peristiwa diambil dari katalog `GET /api/bpa-rules/catalog` dan hanya berisi field skalar non-pribadi.

## Kondisi ALL / ANY

Kondisi disimpan sebagai AST tertutup:

- Grup logika: `{"all": [ ... ]}` atau `{"any": [ ... ]}`.
- Predikat daun: `{"field": "grand_total", "operator": "gt", "value": 50000000}`.
- Kedalaman grup maksimal **3** dan total predikat daun maksimal **20**.
- Nama field wajib huruf kecil, angka, dan garis bawah (`snake_case`), maksimal 80 karakter.
- Tidak ada `eval()` dan tidak ada regex atas pola pengguna sehingga aman dari ReDoS.

Operator yang didukung:

| Operator    | Arti                         | Nilai `value`                         |
| ----------- | ---------------------------- | ------------------------------------- |
| `eq`        | sama dengan                  | skalar                                |
| `neq`       | tidak sama dengan            | skalar                                |
| `gt`        | lebih besar dari             | angka                                 |
| `gte`       | lebih besar atau sama dengan | angka                                 |
| `lt`        | lebih kecil dari             | angka                                 |
| `lte`       | lebih kecil atau sama dengan | angka                                 |
| `in`        | ada dalam daftar             | array skalar (maksimal 100 item)      |
| `not_in`    | tidak ada dalam daftar       | array skalar (maksimal 100 item)      |
| `contains`  | mengandung teks              | skalar                                |
| `is_empty`  | kosong / tidak ada           | tanpa nilai                           |
| `not_empty` | tidak kosong                 | tanpa nilai                           |

Perbandingan numerik (`gt`, `gte`, `lt`, `lte`, serta `eq`/`neq` numerik) memakai presisi desimal skala 4 (`bccomp`). Bentuk JSON kondisi:

```json
{
    "all": [
        { "field": "grand_total", "operator": "gt", "value": 50000000 },
        { "field": "status", "operator": "eq", "value": "confirmed" }
    ]
}
```

AST yang tidak sah ditolak dengan `422` dan kode galat `bpa.invalid_condition_ast`.

## Aksi Aman

Setiap aturan wajib memiliki minimal satu dan maksimal **10** aksi. Empat aksi yang diizinkan:

| Tipe aksi                    | Parameter yang diizinkan                         | Efek                                                                 |
| ---------------------------- | ------------------------------------------------ | -------------------------------------------------------------------- |
| `send_in_app_notification`   | `title` (160), `message` (500)                   | Notifikasi dalam aplikasi untuk pengguna aktif yang berhak          |
| `send_email_notification`    | `subject` (200), `title` (160), `message` (1000) | Antrean email ke penerima terotorisasi yang sama                     |
| `dispatch_webhook`           | `webhook_endpoint_ulid` (ULID 26 karakter)       | Antrean pengiriman webhook ke endpoint aktif milik perusahaan        |
| `create_follow_up_note`      | `note` (500) atau `message` (500)                | Catatan activity log terstruktur tanpa menyentuh jurnal GL           |

Aturan keamanan aksi:

- Tidak ada URL atau alamat email bebas; penerima notifikasi dan email dihitung maksimal **25** pengguna aktif non-terminated di perusahaan peristiwa yang memiliki visibilitas cabang atas cabang peristiwa.
- `dispatch_webhook` hanya menerima ULID endpoint webhook aktif milik perusahaan yang sama dan tetap melalui validasi URL serta perlindungan SSRF yang berlaku.
- `create_follow_up_note` hanya menulis jejak aktivitas (`bpa.follow_up_note`) dan tidak pernah membuat atau mengubah jurnal.
- Konfigurasi aksi yang tidak sah ditolak dengan `422` dan kode galat `bpa.invalid_action_config`.

## Perlindungan Loop Hop-Depth

Setiap `ErpDomainEvent` membawa `hopDepth`. Evaluasi BPA berjalan pada `hopDepth = 0`; event turunan yang dipancarkan dari dalam aksi BPA mewarisi `hopDepth = parent + 1` melalui `BpaExecutionContext::runAtDepth()` yang selalu memulihkan nilai sebelumnya di blok `finally` (aman untuk Octane).

Bila event dengan `hopDepth >= 1` tiba, event tersebut tidak diantrekan untuk evaluasi ulang. Pekerjaan evaluasi tetap mencatat baris eksekusi berstatus `skipped_hop_guard` dengan ringkasan `{"hop_depth": 1}` untuk aturan aktif yang cocok dengan cabang event, tanpa menjalankan aksi apa pun. Dengan begitu rantai otomasi tidak dapat berputar tanpa akhir.

## Simulasi Dry-Run

Sebelum mengaktifkan aturan, buka menu aksi baris **Dry-run Simulation**:

1. Jendela simulasi menampilkan payload JSON awal berisi field skalar yang diizinkan untuk peristiwa aturan.
2. Ubah nilai field sesuai skenario yang ingin diperiksa, lalu tekan **Run Simulation**.
3. Aplikasi memanggil `POST /api/bpa-rules/{ulid}/dry-run` dengan `{"payload": { ... }}`.
4. Hasil menampilkan badge **Conditions matched** atau **Conditions did not match**, beserta daftar aksi yang akan dijalankan bila cocok.

Dry-run hanya mengevaluasi AST kondisi. Dry-run tidak membuat baris `bpa_rule_executions`, tidak mengirim notifikasi atau email, tidak mengirim webhook, tidak menulis activity log, dan tidak menyentuh jurnal. Payload yang bukan objek JSON valid ditolak di sisi antarmuka.

## Riwayat & Audit Eksekusi

Menu aksi baris **Execution History** membuka panel riwayat eksekusi aturan (maksimal 50 baris terbaru dari `GET /api/bpa-rules/{ulid}/executions`). Setiap baris menampilkan peristiwa, status, kunci idempotensi, subjek (bila ada), ringkasan aksi, pesan galat, dan waktu eksekusi.

| Status               | Arti                                                                 |
| -------------------- | -------------------------------------------------------------------- |
| `queued`             | Baris eksekusi dibuat dan sedang diproses                            |
| `executed`           | Kondisi cocok dan seluruh aksi dijalankan atau diantrekan            |
| `skipped_conditions` | Kondisi tidak cocok; tidak ada aksi yang dijalankan                  |
| `skipped_hop_guard`  | Event berantai dengan `hopDepth >= 1` dilewati oleh penjaga loop     |
| `failed`             | Evaluasi atau eksekusi gagal; `error_message` berisi ringkasan galat |

Eksekusi bersifat idempoten per pasangan `(bpa_rule_id, event_idempotency_key)`: event yang sama tidak dijalankan dua kali untuk aturan yang sama. Sebelum menjalankan aksi, pekerja memverifikasi ulang bahwa subjek model masih ada di perusahaan peristiwa. Menghapus aturan akan menghapus seluruh riwayat eksekusinya.

## Membuat & Mengelola Aturan

1. Buka menu **BPA Rules** (`/bpa-rules`) lalu pilih tab **Rule Ledger**.
2. Tekan **New Rule**.
3. Isi **Rule name** dan **Description**, pilih **Domain event**, atur **Priority** (angka kecil dijalankan lebih dulu), aktifkan **Active**, dan bila perlu pilih **Branch scope** (kosongkan untuk semua cabang).
4. Pada bagian **Conditions**, pilih mode **ALL** atau **ANY**, lalu isi baris kondisi: pilih **Field**, **Operator**, dan **Value**. Untuk operator `in`/`not_in`, pisahkan nilai dengan koma. Tekan **Add condition** untuk menambah baris dan ikon tempat sampah untuk menghapus.
5. Pada bagian **Safe actions**, pilih tipe aksi lewat **Action**, isi parameter yang sesuai (judul, pesan, subjek, catatan tindak lanjut, atau ULID endpoint webhook), lalu tekan **Add action** bila perlu.
6. Tekan **Save Rule**. Aturan baru atau perubahan langsung masuk ke daftar.

Daftar aturan dapat dicari melalui kolom pencarian nama aturan dan dibagi per halaman. Setiap baris menampilkan nama aturan, peristiwa, status **Active**/**Inactive**, dan prioritas rata kanan dengan angka tabular. Menu aksi tiga titik pada baris menyediakan **Edit** (memakai ULID aturan), **Dry-run Simulation**, **Execution History**, dan **Delete**. Menghapus aturan memerlukan konfirmasi dan ikut menghapus riwayat eksekusinya.

## Batasan & Perilaku Penting

- Aturan nonaktif tidak dievaluasi dan tidak dihitung ke kuota 25 aturan aktif per peristiwa per perusahaan.
- Prioritas menentukan urutan eksekusi: `priority` terkecil lebih dulu, lalu `id` terkecil.
- Aturan dengan cakupan cabang hanya dievaluasi untuk event pada cabang tersebut; aturan tanpa cabang berlaku untuk seluruh cabang perusahaan.
- Perubahan pada aturan atau peristiwa yang tidak memenuhi skema akan ditolak dengan kode galat stabil: `bpa.unknown_event`, `bpa.invalid_condition_ast`, `bpa.invalid_action_config`, dan `bpa.quota_exceeded`.
- Seluruh URL API dan tautan halaman memakai ULID aturan, bukan ID numerik.

## Pemecahan Masalah

| Gejala                                               | Penyebab & tindakan                                                                                  |
| ---------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| Pesan **You do not have permission**                 | Akun tidak memiliki izin `bpa_rule` atau aturan berada di perusahaan/cabang lain. Minta admin memeriksa izin dan cakupan cabang. |
| Galat **Kuota aturan BPA terlampaui**                | Sudah ada 25 aturan aktif untuk peristiwa tersebut di perusahaan. Nonaktifkan aturan lama atau pilih peristiwa lain. |
| Dry-run selalu **Conditions did not match**          | Periksa nama field dan tipe nilai; bandingkan dengan daftar field katalog peristiwa. Untuk operator numerik, pastikan nilai berupa angka. |
| Riwayat menampilkan **Skipped (hop guard)**          | Event berasal dari rantai aksi BPA sebelumnya (`hopDepth >= 1`) sehingga dilewati untuk mencegah loop. Ini perilaku yang diharapkan. |
| Aturan tidak berjalan pada cabang tertentu           | Periksa cakupan cabang aturan dan cakupan cabang akun Anda. Aturan bercabang hanya mengevaluasi event cabang yang sama. |
