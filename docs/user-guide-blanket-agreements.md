# Panduan: Perjanjian Pembelian Blanket (Blanket Purchase Agreements)

## Gambaran Umum

Modul **Blanket Purchase Agreements** (`/blanket-agreements`) mengelola kontrak induk
pembelian dengan pemasok: harga satuan yang disepakati, kuantitas kontrak, plafon nilai
(`max_amount`), periode berlaku, serta pemakaiannya melalui release call-off yang
membentuk draf **Purchase Order** pada harga kontrak.

Setiap perjanjian memiliki siklus status `draft` -> `active` -> `exhausted` / `expired` ->
`closed`. Release hanya dapat dilakukan saat perjanjian berstatus `active` dan tanggal
release berada di dalam periode `start_date` sampai `end_date`. Perjanjian otomatis
berpindah ke `exhausted` bila seluruh kuantitas item habis atau akumulasi nilai release
mencapai `max_amount`.

## Izin akses

| Izin | Kegunaan |
|---|---|
| `blanket_agreement` | Membuka daftar, detail, dan riwayat release |
| `blanket_agreement.create` | Membuat draf perjanjian beserta item kontrak |
| `blanket_agreement.edit` | Mengubah draf perjanjian dan itemnya |
| `blanket_agreement.delete` | Menghapus draf perjanjian |
| `blanket_agreement.activate` | Mengaktifkan draf perjanjian |
| `blanket_agreement.release` | Melakukan release call-off menjadi draf Purchase Order |
| `blanket_agreement.close` | Menutup perjanjian aktif, habis, atau kedaluwarsa |

Semua endpoint membatasi data ke **perusahaan aktif** dan cabang pengguna. URL publik
perjanjian memakai **ULID** (26 karakter), bukan ID numerik. Record milik perusahaan lain
ditolak dengan 403 `company.scope_forbidden`; record cabang lain dijawab 404.

## Alur singkat

1. Buka menu **Blanket Purchase Agreements** (`/blanket-agreements`).
2. Klik **New Blanket Agreement**, pilih pemasok, isi judul, tanggal mulai dan berakhir,
   mata uang, plafon nilai (opsional), ketentuan, dan catatan. Tambahkan minimal satu
   item kontrak: produk, satuan, deskripsi, harga satuan kesepakatan, dan kuantitas
   kontrak. Nomor otomatis dibuat dengan format `BPA-YYYY-NNNN` per perusahaan bila
   dikosongkan.
3. Simpan sebagai draf. Perjanjian draf masih dapat diubah atau dihapus.
4. Buka detail perjanjian, lalu klik **Activate** untuk mengubah status menjadi `active`.
   Aktivasi mensyaratkan minimal satu item dan `end_date` tidak lebih awal dari
   `start_date`.
5. Pada tab **Contracted Items**, klik **Release Call-Off PO**, pilih gudang, tanggal
   release, dan isi kuantitas per item. Sistem memeriksa sisa kuantitas tiap item dan
   sisa plafon nilai, lalu membuat draf Purchase Order dengan harga kontrak serta mencatat
   riwayat release.
6. Tab **Release History** menampilkan daftar release beserta tautan Purchase Order
   berbasis ULID dan nomor PO.
7. Perjanjian berstatus `active`, `exhausted`, atau `expired` dapat ditutup melalui
   **Close Agreement** dengan menuliskan alasan penutupan. Status `closed` tidak dapat
   dibuka kembali atau menerima release baru.

## Pemakaian dan batas

- Nilai release dihitung dari kuantitas release dikali harga satuan kesepakatan memakai
  presisi desimal (BCMath), tanpa pembulatan float.
- Release ditolak bila kuantitas melebihi sisa `contracted_qty - released_qty` atau total
  release melebihi sisa `max_amount - committed_amount`.
- Release di luar periode perjanjian ditolak.
- Seluruh mutasi kuantitas dan nilai dilakukan dalam satu transaksi dengan penguncian baris
  perjanjian dan item agar release bersamaan tidak melampaui batas.
