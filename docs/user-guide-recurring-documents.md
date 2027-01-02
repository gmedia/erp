# Panduan: Dokumen Berulang AR/AP (Recurring Documents)

## Gambaran Umum

Modul **Recurring Documents** (`/recurring-documents`) mengelola template dokumen keuangan
yang dibuat secara berkala: **Faktur Pelanggan** (AR, `customer_invoice`) dan **Tagihan
Pemasok** (AP, `supplier_bill`). Setiap template menyimpan mitra, cabang, mata uang, tempo
pembayaran, frekuensi jadwal, mode pembuatan (`draft` atau `auto_post`), serta baris item
beserta aturan pajaknya.

Saat jadwal jatuh tempo, sistem membuat dokumen melalui action yang sama dengan pembuatan
dokumen manual. Snapshot pajak PMK 131/2024 dihitung ulang dari `tax_rule_id` pada tanggal
jadwal, sehingga perubahan tarif atau pengali DPP pada aturan pajak selalu mengikuti aturan
yang berlaku saat eksekusi.

## Izin akses

| Izin | Kegunaan |
|---|---|
| `recurring_document` | Membuka daftar, detail, dan riwayat eksekusi |
| `recurring_document.create` | Membuat template dokumen berulang |
| `recurring_document.edit` | Mengubah template, menjeda, dan melanjutkan jadwal |
| `recurring_document.delete` | Menghapus template yang belum memiliki riwayat eksekusi |
| `recurring_document.run` | Menjalankan jadwal secara manual melalui **Run Now** |

Semua endpoint membatasi data ke **perusahaan aktif** dan cabang pengguna. URL publik
dokumen memakai **ULID** (26 karakter), bukan ID numerik. Record milik perusahaan lain
ditolak dengan 403 `company.scope_forbidden`; record cabang lain dijawab 404.

## Alur singkat

1. Buka menu **Recurring Documents** (`/recurring-documents`).
2. Klik **New Recurring Document**, pilih jenis dokumen (Faktur Pelanggan atau Tagihan
   Pemasok), cabang, pelanggan/pemasok, mata uang, tempo pembayaran, frekuensi, interval,
   tanggal mulai, tanggal eksekusi berikutnya, tanggal berakhir (opsional), batas maksimum
   kemunculan (opsional), dan mode pembuatan. Nomor otomatis dibuat dengan format
   `RCI-YYYY-NNNN` untuk AR atau `RCB-YYYY-NNNN` untuk AP bila kode dikosongkan.
3. Tambahkan minimal satu baris item: produk (opsional), akun pendapatan/beban, satuan
   (opsional), deskripsi, kuantitas, harga satuan, diskon persen, aturan pajak (opsional),
   dan persen pajak manual bila tidak memakai aturan pajak.
4. Simpan jadwal. Jadwal aktif akan diproses scheduler `recurring-documents:run` bila
   `next_run_date` sudah jatuh tempo, atau dapat dijalankan segera lewat **Run Now**.
5. Gunakan **Pause** untuk menghentikan sementara jadwal aktif dan **Resume** untuk
   mengaktifkannya kembali. Template yang sudah selesai atau dibatalkan tidak dapat diubah.
6. Buka **View Detail** untuk melihat baris template dan **Run History** beserta tautan
   faktur/tagihan yang dihasilkan, status eksekusi, dan pesan kegagalan.

## Mode pembuatan dan idempotensi

- Mode `draft` membuat Faktur Pelanggan/Tagihan Pemasok berstatus draf tanpa posting jurnal.
- Mode `auto_post` membuat dokumen lalu memanggil action posting yang sudah ada. Bila
  posting gagal (misalnya periode akuntansi ditutup atau akun kontrol belum tersedia),
  seluruh pembuatan dokumen dibatalkan dan riwayat eksekusi mencatat status `failed`
  beserta pesan yang aman; `next_run_date` tidak dimajukan.
- Setiap eksekusi memakai kunci idempotensi unik per `(recurring_document_id, scheduled_date)`.
  Menjalankan scheduler atau **Run Now** berulang untuk tanggal jadwal yang sama tidak
  membuat dokumen ganda.
- Kemajuan jadwal memakai perhitungan akhir bulan tanpa overflow (misalnya 31 Januari
  menjadi 28/29 Februari). Jadwal otomatis berstatus `completed` saat mencapai
  `max_occurrences` atau ketika tanggal jadwal berikutnya melewati `end_date`.
