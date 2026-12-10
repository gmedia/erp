# Panduan: Payment Gateway (Pembayaran Online)

## Gambaran Umum

Halaman **Gerbang Pembayaran** (`/admin/payment-gateways`) di grup **Admin** menghubungkan perusahaan Anda dengan penyedia pembayaran online (**Xendit** dan **Duitku**). Setelah dikonfigurasi, staf keuangan dapat menerbitkan instruksi pembayaran **virtual account (VA)** atau **QRIS** langsung dari faktur pelanggan. Pelunasan dari penyedia diterima lewat webhook, dicatat otomatis ke jurnal, lalu dicocokkan dengan pencairan di rekening koran saat rekonsiliasi bank.

Alur ringkas:

1. Admin membuat konfigurasi gateway per perusahaan (driver, kredensial, kanal, kebijakan biaya, akun GL).
2. Admin mendaftarkan **URL webhook** konfigurasi itu di dasbor penyedia.
3. Staf penjualan/keuangan menerbitkan VA atau QRIS dari faktur pelanggan.
4. Pelanggan membayar; penyedia memanggil webhook; faktur dan jurnal diperbarui.
5. Saat dana masuk ke rekening bank, staf mencocokkan mutasi bank sebagai **batch settlement** pada rekonsiliasi bank.

Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**). Sesuaikan dengan data perusahaan Anda. Data selalu terbatas pada **perusahaan aktif** Anda; kredensial dan secret webhook tidak pernah ditampilkan kembali setelah disimpan.

## Akses & Izin

| Izin                                          | Kegunaan                                                          |
| --------------------------------------------- | ----------------------------------------------------------------- |
| `payment_gateway_config`                      | Melihat daftar konfigurasi gateway                                |
| `payment_gateway_config.create` / `.edit` / `.delete` | Membuat, mengubah, dan menghapus konfigurasi              |
| `payment_intent`                              | Melihat instruksi pembayaran online                               |
| `payment_intent.create`                       | Menerbitkan VA/QRIS dari faktur (dan melihat kanal aktif)         |
| `payment_intent.cancel` / `.inquire` / `.replay` | Membatalkan, mengecek status, dan memproses ulang instruksi    |

Menu **Gerbang Pembayaran** tampil di grup **Admin** bila Anda memiliki izin `payment_gateway_config`.

## Menyiapkan Akun GL

Sebelum mengaktifkan gateway, pastikan akun berikut tersedia pada COA perusahaan (dibuat otomatis oleh migrasi sistem):

| Akun    | Nama                                   | Fungsi                                                                 |
| ------- | -------------------------------------- | ---------------------------------------------------------------------- |
| `11130` | Payment Gateway Clearing               | **Akun kliring**: menampung dana yang sudah dibayar pelanggan namun belum dicairkan ke bank |
| `52210` | Payment Gateway & Merchant Fee Expense | **Beban MDR/biaya merchant** yang dipotong penyedia saat pencairan     |
| Bank    | Rekening bank perusahaan               | **Akun bank penyelesaian**: rekening tempat penyedia mencairkan dana   |

Jurnal otomatis:

- **Saat pelanggan membayar**: Debit `11130` (kliring), Kredit Piutang Usaha.
- **Saat dana dicairkan ke bank**: Debit Bank (nilai bersih), Debit `52210` (biaya merchant), Kredit `11130` (kliring).

Akun `11130` bertipe aset lancar dan `52210` bertipe beban; keduanya tidak boleh dipasang di bawah akun leaf aktif lain.

## Menambah Konfigurasi Gateway

1. Buka **Admin > Gerbang Pembayaran**, lalu tekan **Tambah**.
2. Pilih **Penyedia** (Xendit atau Duitku). Satu perusahaan hanya boleh memiliki satu konfigurasi per penyedia.
3. Isi **Label tampilan** (mis. `Gerbang Pembayaran VA & QRIS Utama`).
4. Atur **Mode sandbox** (aktif untuk uji coba, nonaktifkan untuk produksi) dan **Aktif**.
5. Isi **Kredensial penyedia** (lihat bagian berikutnya).
6. Isi **Secret webhook / token callback**.
7. Pilih **Kanal yang didukung** dan **Kebijakan biaya**.
8. Pilih **Akun kliring**, **Akun beban biaya merchant**, dan **Akun bank penyelesaian**.
9. Tekan **Simpan Gateway**.

Konfigurasi baru sebaiknya disimpan dalam mode sandbox dulu. Konfigurasi tidak dapat diaktifkan bila kredensial wajib atau secret webhook belum lengkap.

## Konfigurasi Driver Xendit

| Field                      | Keterangan                                                        |
| -------------------------- | ----------------------------------------------------------------- |
| **Kunci rahasia**          | Secret API key dari dasbor Xendit (wajib)                         |
| **Versi API**              | Versi API Xendit yang dipakai (sesuai akun Anda)                  |
| **URL kembali sukses**     | Opsional, tujuan pelanggan setelah pembayaran                     |
| **Base URL**               | Opsional; harus HTTPS tanpa kredensial tertanam                   |
| **Secret webhook**         | Callback token dari dasbor Xendit; dipakai memverifikasi webhook  |

Langkah di dasbor Xendit: buat API key dengan izin pembayaran, salin callback verification token, lalu daftarkan URL webhook (lihat bagian URL Webhook) untuk event virtual account dan QRIS.

## Konfigurasi Driver Duitku

| Field                      | Keterangan                                                        |
| -------------------------- | ----------------------------------------------------------------- |
| **Kode merchant**          | Merchant code dari dasbor Duitku (wajib)                          |
| **Kunci API**              | API key proyek Duitku (wajib); juga dipakai memverifikasi callback |
| **URL callback / URL kembali** | Opsional                                                      |
| **Base URL sandbox / produksi** | Opsional; harus HTTPS tanpa kredensial tertanam           |
| **Secret webhook**         | Token callback yang disepakati dengan Duitku                      |

Langkah di dasbor Duitku: ambil kode merchant dan API key proyek, lalu isi **URL callback** proyek dengan URL webhook konfigurasi ini.

## Kanal Virtual Account & QRIS

Pada bagian **Kanal yang didukung**, centang kanal yang ingin ditawarkan ke pelanggan, dikelompokkan per kategori:

- **Virtual account**: pelanggan mentransfer ke nomor VA khusus faktur.
- **QRIS**: pelanggan memindai kode QR dari aplikasi bank atau dompet digital.

Minimal satu kanal harus dipilih. Hanya kanal aktif pada konfigurasi aktif yang muncul di dialog **Bayar online** pada faktur. Kanal hanya mendukung faktur bermata uang **IDR**.

## Kebijakan Biaya: Merchant vs Pelanggan

Field **Kebijakan biaya** menentukan siapa yang menanggung biaya penyedia:

| Kebijakan                          | Perilaku                                                                                         |
| ---------------------------------- | ------------------------------------------------------------------------------------------------ |
| **Biaya ditanggung merchant**      | Pelanggan membayar tepat sebesar sisa tagihan. Biaya penyedia dipotong saat pencairan dan dicatat ke beban `52210`. |
| **Biaya ditanggung pelanggan (biaya layanan)** | Pelanggan membayar sisa tagihan **ditambah biaya layanan**. Isi **nominal tetap** dan/atau **persen** per kanal; angka desimal biasa saja (mis. `4000` atau `0.70`, tanpa notasi ilmiah). |

Pada mode pelanggan, dialog bayar menampilkan **Pokok tagihan**, **Biaya layanan**, dan **Total dibayar**. Biaya layanan hanya menambah nominal yang ditagihkan ke pelanggan; pokok tagihan faktur tetap sama.

## URL Webhook Unik per Konfigurasi

Setiap konfigurasi memiliki **URL webhook** unik yang memuat penyedia dan **ULID** konfigurasi:

```
https://erp.perusahaan.contoh/api/webhooks/payment-gateways/{driver}/{ulid-konfigurasi}
```

Cara memakai:

1. Simpan konfigurasi terlebih dahulu; URL tampil pada form ubah dan di kolom aksi daftar.
2. Tekan **Salin URL webhook** pada baris konfigurasi, atau salin dari form **URL webhook**.
3. Tempelkan URL itu di dasbor penyedia (callback/webhook VA dan QRIS).
4. Pastikan **Secret webhook** di ERP sama dengan token/kunci di dasbor penyedia.

Webhook tanpa autentikasi sesi; keabsahannya diverifikasi dengan secret webhook (dan, bila diisi, daftar IP yang diizinkan). Webhook yang tidak valid ditolak, dan pengiriman ganda dari penyedia tidak membuat pembayaran ganda.

## Menerbitkan VA & QRIS dari Faktur Pelanggan

1. Buka **Faktur Pelanggan** dan pilih faktur yang masih memiliki sisa tagihan.
2. Tekan **Bayar online**.
3. Pilih **Payment gateway**, **Metode pembayaran** (Virtual account atau QRIS), dan **Kanal**.
4. Tekan **Terbitkan instruksi pembayaran**.
5. Untuk **virtual account**, ERP menampilkan **Nomor virtual account** yang dapat disalin. Untuk **QRIS**, ERP menampilkan kode QR (SVG dirender lokal di browser, tanpa layanan gambar pihak ketiga).
6. Bagikan nomor VA atau kode QR ke pelanggan, perhatikan batas waktu **Bayar sebelum**.
7. Gunakan **Cek status** untuk menanyakan status ke penyedia, atau **Batalkan instruksi** bila pembayaran tidak jadi dilakukan.

Setelah penyedia mengirim webhook lunas, tampil pesan **Pembayaran diterima** dan faktur diperbarui otomatis. Satu faktur hanya memiliki satu instruksi aktif; penerbitan ulang dengan kunci idempotensi yang sama mengembalikan instruksi yang sudah ada. Bila periode pembukuan atau pemetaan akun belum siap, pembayaran ditahan untuk ditinjau dan dapat diproses ulang (**replay**) setelah periode dibuka.

## Rekonsiliasi Batch Settlement Rekening Koran

Penyedia mencairkan dana ke bank secara kolektif (batch), sehingga satu mutasi kredit di rekening koran dapat mewakili banyak pembayaran.

1. Buka **Rekonsiliasi Bank** (`/bank-reconciliations`) dan pilih rekonsiliasi rekening penyelesaian.
2. Pada mutasi kredit masuk yang belum dicocokkan, pilih aksi pencocokan **batch gateway**.
3. Pilih konfigurasi gateway dan **pembayaran (payment intent) lunas** yang termasuk dalam pencairan itu.
4. Periksa nominal bersih dan **selisih biaya** (biaya merchant yang dipotong penyedia).
5. Konfirmasi. ERP membuat jurnal pencairan: Debit Bank, Debit beban `52210`, Kredit kliring `11130`, lalu menandai mutasi bank sebagai cocok.

Pencocokan ditolak bila:

- Pencairan melebihi saldo kliring `11130` yang belum dicairkan untuk pembayaran terpilih.
- Pembayaran terpilih belum lunas, bukan milik konfigurasi itu, atau sudah dicairkan.
- Mutasi bank bukan kredit masuk yang belum dicocokkan, atau rekonsiliasi sudah ditutup.
- Selisih biaya tidak wajar besarnya (perlu konfirmasi eksplisit setelah memeriksa pembayaran).
- Akun bank, kliring, atau beban biaya tidak memiliki padanan akun aktif pada tanggal mutasi.

Setelah semua mutasi cocok, saldo `11130` untuk pembayaran yang dicairkan menjadi nol.

## Mengubah, Menonaktifkan, dan Menghapus

- **Ubah**: kredensial dan secret yang tersimpan tidak ditampilkan. Kosongkan field untuk mempertahankan nilai saat ini; isi untuk menggantinya.
- **Aktifkan / Nonaktifkan**: gunakan sakelar status di daftar. Menonaktifkan menyembunyikan kanal dari dialog bayar faktur.
- **Hapus**: hanya untuk konfigurasi yang belum memiliki instruksi pembayaran atau riwayat webhook. Bila sudah ada, nonaktifkan saja.

## Pemecahan Masalah

| Gejala                                            | Penyebab & solusi                                                                 |
| ------------------------------------------------- | --------------------------------------------------------------------------------- |
| Konfigurasi tidak bisa diaktifkan                 | Kredensial wajib atau secret webhook belum lengkap. Lengkapi lalu simpan.         |
| Tombol **Bayar online** tidak menampilkan kanal   | Tidak ada konfigurasi aktif dengan kanal terpilih, atau faktur bukan IDR.         |
| Pembayaran sudah dilakukan tetapi faktur belum lunas | Periksa URL webhook dan secret di dasbor penyedia; gunakan **Cek status**.      |
| Pembayaran tertahan untuk ditinjau                | Periode fiskal atau pemetaan akun belum siap. Buka periode, lalu **replay**.      |
| Batch settlement ditolak                          | Lihat daftar penyebab pada bagian Rekonsiliasi Batch Settlement di atas.          |
