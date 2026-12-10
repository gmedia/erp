# Panduan: Portal Eksternal

## Gambaran Umum

Portal eksternal memberi pelanggan dan vendor akses mandiri tanpa akun staf internal. Setiap
akun portal terikat ke satu perusahaan dan satu pihak (`customer` atau `supplier`); seluruh
kueri dikunci ke pasangan `(company_id, customer_id | supplier_id)` tersebut. Portal memakai
token terpisah dari sesi staf, sehingga membuka portal tidak menimpa sesi ERP internal.

Halaman yang tersedia saat ini: **Portal Mandiri Vendor** di `/portal/vendor` dengan login di
`/portal/login`.

## Portal Mandiri Vendor

### Masuk ke portal

1. Buka `/portal/login`.
2. Isi **Kode perusahaan** (kode perusahaan pada data Perusahaan), **Email**, dan **Kata sandi**
   akun portal vendor.
3. Klik **Masuk**. Bila akun aktif dan portal diaktifkan administrator, Anda diarahkan ke
   ruang kerja vendor.

Pesan gagal masuk bersifat umum agar tidak membocorkan daftar akun. Akun yang bukan vendor
ditolak dan diminta memakai akun vendor.

### Ringkasan

Empat kartu ringkasan menampilkan:

- **Pesanan Pembelian Terbuka** — PO berstatus terkonfirmasi atau diterima sebagian.
- **Tagihan Diajukan** — tagihan yang diajukan melalui akun portal ini.
- **Pencairan Tertunda** — sisa tagihan yang masih harus dibayar pembeli.
- **Dibayar Tahun Ini** — total pembayaran terkonfirmasi pada tahun berjalan.

### Pesanan Pembelian

Tab **Pesanan Pembelian** menampilkan PO yang dikirim pembeli ke perusahaan Anda. Klik
**Lihat** untuk membuka rincian baris, total, dan status konfirmasi.

- Tombol **Konfirmasi PO** tersedia untuk PO berstatus `confirmed` atau `partially_received`
  yang belum dikonfirmasi. Konfirmasi bersifat idempoten dan tidak mengubah status pipeline
  internal pembeli.
- PO yang sudah selesai atau diterima penuh hanya dapat dilihat.
- Tanggapan RFQ belum tersedia pada rilis API portal vendor ini; workspace menampilkan PO dan
  konfirmasi PO.

### Tagihan Vendor

Tab **Tagihan Vendor** menampilkan tagihan perusahaan Anda beserta status peninjauan pembeli
(`draft`, `pending_review`, dan seterusnya). Klik **Lihat** untuk membuka rincian baris dan
bukti faktur.

#### Mengajukan tagihan

1. Klik **Ajukan Tagihan Vendor**.
2. Pilih **Pesanan pembelian** yang memenuhi syarat; baris PO dimuat otomatis.
3. Isi **Nomor faktur pemasok**, tanggal faktur, tanggal tagihan, dan jatuh tempo.
4. Sesuaikan kuantitas, harga satuan, diskon, dan pajak per baris bila perlu. Baris dengan
   kuantitas `0` tidak dikirim.
5. Unggah **Bukti faktur** (PDF, JPG, atau PNG maksimal 10 MB). Berkas diunggah per potongan
   ke backend melalui chunk upload aman; form hanya mengirim token unggahan.
6. Klik **Ajukan Tagihan Vendor**.

Tagihan selalu dibuat berstatus `draft` tanpa jurnal GL. Staf AP internal meninjau dan
mengonfirmasi tagihan sebelum menjadi utang resmi (pemisahan tugas). Nomor faktur pemasok
tidak boleh duplikat, dan kuantitas kumulatif lintas tagihan tidak boleh melebihi kuantitas PO.

### Pencairan

Tab **Pencairan** memantau pembayaran utang (`ApPayment`) yang sudah dikonfirmasi pembeli:
nomor pembayaran, tanggal, metode, referensi, total, alokasi tagihan, dan status. Pembayaran
berstatus draf internal tidak pernah ditampilkan ke vendor.

### Keamanan dan batas akses

- URL resource memakai ULID, bukan id numerik. ULID bukan kontrol akses: otorisasi tetap
  dijalankan di server berdasarkan akun portal dan perusahaannya.
- Token portal hanya berlaku untuk `/api/portal/v1/*`; token staf internal dan token tipe
  portal lain ditolak.
- Bila sesi kedaluwarsa, halaman kembali ke login dan token lokal dibersihkan.
