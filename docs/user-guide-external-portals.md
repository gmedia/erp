# Panduan: Portal Eksternal

## Gambaran Umum

Portal eksternal memberi pelanggan dan vendor akses mandiri tanpa akun staf internal. Setiap akun portal terikat ke satu perusahaan dan satu pihak (`customer` atau `supplier`); seluruh kueri dikunci ke pasangan `(company_id, customer_id | supplier_id)` tersebut. Portal memakai token terpisah dari sesi staf, sehingga membuka portal tidak menimpa sesi ERP internal.

| Permukaan | Rute | Pengguna |
| --------- | ---- | -------- |
| Login portal | `/portal/login` | Pelanggan dan vendor (akun portal) |
| Ruang kerja pelanggan | `/portal/customer` | Pelanggan (akun portal `customer`) |
| Ruang kerja vendor | `/portal/vendor` | Vendor (akun portal `supplier`) |
| Manajemen akun portal | `/portal-accounts` | Staf internal dengan izin `portal_accounts` |

Akses portal bersifat **per perusahaan**. Perusahaan harus aktif dan opsi **Portal** pada data perusahaan harus diaktifkan lebih dulu; bila belum, login ditolak dan banner peringatan tampil di halaman **Akun Portal**. Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**); nama dan logo yang tampil selalu diambil dari pengaturan perusahaan, bukan ditulis di dalam kode.

## Login Portal

1. Buka `/portal/login`.
2. Isi **Kode perusahaan** (kode entitas yang diberikan staf, mis. `PERUSAHAAN-CONTOH`).
3. Isi **Email** dan **Kata sandi** akun portal Anda.
4. Tekan **Masuk**. Akun pelanggan diarahkan ke `/portal/customer` dan akun vendor diarahkan ke `/portal/vendor`; akun yang membuka ruang kerja tipe lain otomatis diarahkan ke portal yang sesuai.

Halaman login ini dipakai bersama oleh kedua tipe akun; tidak ada halaman login terpisah untuk pelanggan dan vendor. Saat berganti akun tanpa memuat ulang peramban, cache data portal milik akun sebelumnya dibersihkan sehingga data tidak bocor antar pihak.

Ketentuan keamanan:

- Kredensial yang salah dan perusahaan yang tidak dikenal dijawab dengan pesan yang sama, sehingga halaman ini tidak dapat dipakai menebak akun.
- Akun yang dinonaktifkan staf akan ditolak meskipun kata sandinya benar.
- Sesi portal disimpan pada kunci penyimpanan khusus portal. Membuka aplikasi internal di peramban yang sama tidak memakai token portal, dan sebaliknya.
- Gunakan tombol **Keluar** di kanan atas ruang kerja untuk mengakhiri sesi. Token portal langsung dicabut di server.

## Dasbor Pelanggan

Setelah login, ruang kerja `/portal/customer` menampilkan ringkasan akun:

| Kartu | Arti |
| ----- | ---- |
| Faktur terbuka | Jumlah faktur yang masih memiliki sisa tagihan |
| Total tagihan | Sisa tagihan seluruh faktur terbuka |
| Jatuh tempo | Bagian tagihan yang sudah melewati tanggal jatuh tempo |
| Pesanan aktif | Pesanan penjualan yang masih berjalan |
| Pembayaran terbaru | Penerimaan pembayaran final dalam 90 hari terakhir |

Di bawah kartu ringkasan terdapat tiga tab: **Faktur**, **Pesanan**, dan **Pembayaran**. Tombol **Muat ulang** mengambil data terbaru dari server. Semua data selalu dibatasi pada perusahaan dan pelanggan milik akun yang login.

## Faktur dan Pembayaran Online

Tab **Faktur** menampilkan nomor faktur, tanggal, jatuh tempo, status, dan sisa tagihan. Tekan **Lihat** pada baris faktur untuk membuka dialog detail berisi:

- ringkasan nilai (subtotal, pajak, total, sudah dibayar, sisa),
- daftar barang/jasa,
- **Faktur Pajak** yang sudah terbit (bila ada),
- instruksi pembayaran online yang masih aktif.

Untuk membayar:

1. Tekan **Bayar Online** di dialog detail faktur (hanya tersedia bila gateway aktif dan mata uang faktur IDR).
2. Pilih kategori kanal: **Virtual Account** atau **QRIS**, lalu pilih kanal yang tersedia.
3. Tekan **Terbitkan Instruksi**.
4. Salin **nomor VA** (tombol salin) atau pindai **kode QRIS** yang tampil.
5. Selesaikan pembayaran di aplikasi bank/e-wallet Anda sebelum waktu kedaluwarsa.
6. Tutup dialog pembayaran, lalu tekan **Muat ulang** pada header portal untuk memuat ulang status pembayaran faktur. Status lunas akan memperbarui sisa tagihan pada ringkasan.

Instruksi yang masih aktif dikembalikan apa adanya bila Anda menekan **Terbitkan Instruksi** lagi dengan kanal yang sama, sehingga tidak ada tagihan ganda. Bila kanal yang dipilih tidak lagi aktif, sistem menampilkan pesan agar memilih kanal lain.

## Pesanan dan Pengiriman Pelanggan

Tab **Pesanan** menampilkan pesanan penjualan yang sudah dikonfirmasi beserta status pengiriman. Tekan **Lihat** untuk melihat:

- rincian barang, jumlah, jumlah terkirim, dan jumlah tertagih,
- nilai pesanan, nilai sudah ditagih, dan sisa belum ditagih,
- daftar **Surat Jalan** dengan tanggal kirim, status, nomor resi, dan alamat pengiriman.

Draf dan pesanan yang masih menunggu persetujuan internal tidak pernah tampil di portal. Linimasa pengiriman mengikuti status surat jalan: disiapkan, dikirim, lalu diterima.

## Riwayat Pembayaran Pelanggan

Tab **Pembayaran** menampilkan penerimaan piutang (`ArReceipt`) yang sudah final beserta nomor, tanggal, metode, dan nominalnya. Tekan **Lihat** untuk melihat alokasi pembayaran ke masing-masing faktur, termasuk diskon dan potongan pajak yang diberikan. Draf dan penerimaan yang dibatalkan tidak ditampilkan.

## Portal Mandiri Vendor

### Ringkasan

Empat kartu ringkasan menampilkan:

- **Pesanan Pembelian Terbuka** — PO berstatus terkonfirmasi atau diterima sebagian.
- **Tagihan Diajukan** — tagihan yang diajukan melalui akun portal ini.
- **Pencairan Tertunda** — sisa tagihan yang masih harus dibayar pembeli.
- **Dibayar Tahun Ini** — total pembayaran terkonfirmasi pada tahun berjalan.

### Pesanan Pembelian

Tab **Pesanan Pembelian** menampilkan PO yang dikirim pembeli ke perusahaan Anda. Klik **Lihat** untuk membuka rincian baris, total, dan status konfirmasi.

- Tombol **Konfirmasi PO** tersedia untuk PO berstatus `confirmed` atau `partially_received` yang belum dikonfirmasi. Konfirmasi bersifat idempoten dan tidak mengubah status pipeline internal pembeli.
- PO yang sudah selesai atau diterima penuh hanya dapat dilihat.
- Tanggapan RFQ belum tersedia pada rilis API portal vendor ini; workspace menampilkan PO dan konfirmasi PO.

### Tagihan Vendor

Tab **Tagihan Vendor** menampilkan tagihan perusahaan Anda beserta status peninjauan pembeli (`draft`, `pending_review`, dan seterusnya). Klik **Lihat** untuk membuka rincian baris dan bukti faktur.

#### Mengajukan tagihan

1. Klik **Ajukan Tagihan Vendor**.
2. Pilih **Pesanan pembelian** yang memenuhi syarat; baris PO dimuat otomatis.
3. Isi **Nomor faktur pemasok**, tanggal faktur, tanggal tagihan, dan jatuh tempo.
4. Sesuaikan kuantitas, harga satuan, diskon, dan pajak per baris bila perlu. Baris dengan kuantitas `0` tidak dikirim.
5. Unggah **Bukti faktur** (PDF, JPG, atau PNG maksimal 10 MB). Berkas diunggah per potongan ke backend melalui chunk upload aman; form hanya mengirim token unggahan.
6. Klik **Ajukan Tagihan Vendor**.

Tagihan selalu dibuat berstatus `draft` tanpa jurnal GL. Staf AP internal meninjau dan mengonfirmasi tagihan sebelum menjadi utang resmi (pemisahan tugas). Nomor faktur pemasok tidak boleh duplikat, dan kuantitas kumulatif lintas tagihan tidak boleh melebihi kuantitas PO.

### Pencairan

Tab **Pencairan** memantau pembayaran utang (`ApPayment`) yang sudah dikonfirmasi pembeli: nomor pembayaran, tanggal, metode, referensi, total, alokasi tagihan, dan status. Pembayaran berstatus draf internal tidak pernah ditampilkan ke vendor.

## Akun Portal (Back Office)

Halaman **Akun Portal** (`/portal-accounts`) dipakai staf internal untuk memprovisikan akun pelanggan dan vendor. Menu ini hanya muncul bila Anda memiliki izin `portal_accounts`.

| Izin | Kegunaan |
| ---- | -------- |
| `portal_accounts` | Melihat daftar akun portal perusahaan aktif |
| `portal_accounts.create` | Membuat akun portal baru |
| `portal_accounts.edit` | Mengubah nama/email, mengaktifkan/menonaktifkan, dan mereset kata sandi |
| `portal_accounts.delete` | Menghapus akun portal |

Membuat akun:

1. Tekan **Tambah Akun**.
2. Pilih **Tipe portal** (Pelanggan atau Pemasok), lalu pilih pihak yang ditautkan.
3. Isi **Nama**, **Email**, dan **Kata sandi** awal (minimal 8 karakter).
4. Aktifkan **Status aktif** bila akun boleh langsung login.
5. Tekan **Simpan**.

Tindakan lain:

- **Aktifkan/Nonaktifkan**: mengubah status akun. Deaktivasi langsung mencabut seluruh token akun tersebut.
- **Reset kata sandi**: membuka dialog kata sandi baru. Setelah disimpan, semua sesi lama akun itu berakhir.
- **Hapus**: menghapus akun portal. Akun yang masih tertaut tidak dapat dihapus dari master pelanggan/pemasok sampai akun portalnya dihapus lebih dulu.

Banner di atas tabel menunjukkan status gerbang portal perusahaan aktif. Bila **Portal belum diaktifkan**, aktifkan opsi Portal pada data perusahaan di halaman **Perusahaan** sebelum membagikan kredensial ke pelanggan atau vendor.

## Rekonsiliasi Bank Otomatis

Halaman **Rekonsiliasi Bank** (`/bank-reconciliations`) dipakai staf keuangan untuk mencocokkan mutasi rekening bank dengan jurnal yang sudah diposting. Data portal pelanggan/pemasok tidak mengubah rekonsiliasi; modul ini melengkapi alur pembayaran dan penerimaan yang tampil di portal.

### Mengimpor mutasi bank

1. Buka rekonsiliasi berstatus **In Progress**.
2. Tekan **Impor Mutasi**.
3. Pilih berkas CSV atau TXT rekening koran. Berkas diunggah per potongan ke backend melalui chunk upload aman; form hanya mengirim token unggahan.
4. Petakan kolom berkas ke kolom standar: tanggal, keterangan, referensi, debit, kredit, dan saldo (opsional).
5. Tekan **Impor**. Ringkasan menampilkan jumlah baris yang masuk dan baris duplikat yang dilewati.

Impor bersifat idempoten per rekening bank: setiap baris memiliki sidik jari deterministik, sehingga mengimpor ulang berkas yang tumpang tindih tidak membuat baris ganda. Berkas asli disimpan di penyimpanan privat dan hanya dapat diunduh melalui endpoint ber-otorisasi.

### Aturan pencocokan otomatis

Aturan disimpan per perusahaan dan dapat dibatasi ke satu rekening bank atau berlaku untuk semua rekening. Setiap aturan memiliki:

- **Prioritas** — angka lebih kecil dijalankan lebih dahulu.
- **Toleransi tanggal** — 0 sampai 30 hari.
- **Toleransi nominal** — dihitung dengan BCMath, tanpa pembulatan float.
- **Pola referensi** dan **kata kunci keterangan** — pencocokan literal tanpa membedakan huruf besar/kecil, bukan ekspresi reguler.
- **Konfirmasi otomatis untuk nominal persis** — bila aktif dan toleransi nominal `0.00`, pasangan langsung berstatus **Matched**; selain itu pasangan berstatus **Proposed** untuk ditinjau.

Tekan **Aturan Pencocokan** untuk menambah, mengubah, menonaktifkan, atau menghapus aturan. Bila perusahaan belum memiliki aturan aktif, sistem memakai aturan cadangan: nominal persis dengan toleransi tanggal bawaan dan selalu berstatus **Proposed**.

### Meninjau hasil pencocokan

Tab **Baris Mutasi** menampilkan status setiap baris:

| Status | Arti |
| ------ | ---- |
| **Unmatched** | Belum ada pasangan jurnal. |
| **Proposed** | Ada kandidat jurnal, menunggu konfirmasi staf. |
| **Matched** | Sudah dipasangkan ke baris jurnal. |
| **Ignored** | Baris sengaja diabaikan. |

Untuk setiap baris **Proposed**, tekan **Konfirmasi** setelah memeriksa kandidat. Gunakan **Lepas** untuk membatalkan pasangan. Satu baris jurnal tidak dapat dipakai dua baris mutasi, dan kandidat selalu dibatasi pada akun bank, perusahaan, serta periode rekonsiliasi yang sama. Setelah semua baris ditinjau, selesaikan rekonsiliasi dari tombol **Selesaikan**.

## Ekspor Pembayaran Bank H2H

Ekspor **Bank Host-to-Host (H2H)** mengubah pembayaran utang (`ApPayment`) yang sudah dikonfirmasi menjadi berkas instruksi transfer massal untuk bank. Pada rilis ini pembuatan batch dilakukan melalui endpoint back-office; tidak ada tombol khusus di portal pelanggan atau vendor.

### Syarat pembayaran

Satu batch hanya boleh berisi pembayaran yang:

- berstatus **confirmed**,
- berasal dari perusahaan yang sama,
- memakai akun bank sumber yang sama,
- memakai mata uang yang sama, dan
- belum masuk batch aktif lain (`draft`, `approved`, atau `exported`).

### Alur maker-checker

1. **Maker** membuat batch dari daftar pembayaran (`POST /api/ap-disbursement-batches`). Batch lahir berstatus **Draft** dengan nomor `H2H-YYYY-NNNNNN`.
2. **Checker** yang berbeda menyetujui batch (`POST /api/ap-disbursement-batches/{ulid}/approve`). Pembuat batch tidak boleh menyetujui batch-nya sendiri; percobaan tersebut ditolak dengan kode `banking.h2h_self_approval_forbidden`.
3. Setelah disetujui, batch diekspor (`POST /api/ap-disbursement-batches/{ulid}/export`). Berkas instruksi disimpan di penyimpanan privat beserta checksum SHA-256 dan diunduh melalui endpoint ber-otorisasi (`GET /api/ap-disbursement-batches/{ulid}/download`).
4. Batch berstatus **Draft** atau **Approved** dapat dibatalkan. Pembatalan melepaskan pembayaran agar dapat dimasukkan ke batch lain.

Batch yang sudah **Exported** tidak dapat dibatalkan atau diubah. Nomor pembayaran, nama penerima, kode bank, nomor rekening, nominal, dan catatan referensi ditampilkan pada rincian batch. Seluruh nominal dihitung sebagai desimal; tidak ada pembulatan float pada total kontrol.

## Adapter PJAP CoreTax Opsional

Adapter **PJAP/CoreTax API** bersifat opsional dan **nonaktif secara bawaan**. Ekspor XML/CSV mandiri tetap menjadi jalur utama dan tidak memerlukan konfigurasi ini.

### Mengatur koneksi

1. Buka pengaturan ekspor Coretax.
2. Isi **Driver**, **Endpoint URL**, **API key**, dan **Webhook secret** bila perusahaan memakai penyedia PJAP.
3. Aktifkan opsi **Aktif** hanya setelah endpoint dan kredensial diverifikasi.
4. Simpan. Kredensial disimpan terenkripsi dan tidak pernah dikembalikan oleh API; respons hanya menunjukkan apakah kredensial sudah terisi.

Konfigurasi dibaca dan diubah melalui `GET /api/tax/pjap-config` dan `PUT /api/tax/pjap-config`. Setiap perusahaan memiliki satu konfigurasi; konfigurasi perusahaan lain tidak terlihat.

### Gerbang U6 wajib

Pengiriman batch ke PJAP (`POST /api/coretax-exports/batches/{ulid}/submit-pjap`) hanya berjalan bila seluruh syarat berikut terpenuhi:

- batch sudah selesai diproses dan bukan simulasi,
- templat ekspor aktif dan sudah disetujui konsultan pajak,
- jejak persetujuan konsultan tercatat pada batch,
- batch memiliki minimal satu dokumen, dan
- seluruh dokumen konstituen sudah berstatus diekspor/dilaporkan.

Bila PJAP belum aktif atau belum dikonfigurasi, permintaan ditolak dengan kode `tax.pjap_disabled` dan ekspor mandiri tetap dapat dilakukan. Status pengiriman dikembalikan secara sinkron; tidak ada endpoint webhook publik. Pengiriman ulang untuk batch yang sama bersifat idempoten dan tidak memanggil penyedia dua kali.

## Keamanan dan Pemecahan Masalah

| Gejala | Penyebab umum | Tindakan |
| ------ | ------------- | -------- |
| Login ditolak "Kredensial tidak valid" | Email/kata sandi salah, atau kode perusahaan salah | Periksa kembali kode perusahaan dan kredensial dari staf |
| Login ditolak "Portal dinonaktifkan" | Opsi Portal perusahaan belum aktif | Staf mengaktifkan opsi Portal pada data perusahaan |
| Login ditolak "Akun tidak aktif" | Akun dinonaktifkan staf | Staf mengaktifkan kembali akun di `/portal-accounts` |
| Tombol Bayar Online tidak muncul | Gateway belum aktif atau faktur bukan IDR | Hubungi staf keuangan |
| Kanal VA/QRIS kosong | Admin belum mengaktifkan kanal pada konfigurasi gateway | Staf memeriksa konfigurasi gateway perusahaan |
| Sesi berakhir sendiri | Kata sandi direset atau akun dinonaktifkan | Login ulang dengan kredensial terbaru |

Catatan keamanan:

- Jangan membagikan tautan portal atau kredensial melalui kanal publik.
- Token portal hanya berlaku untuk endpoint `/api/portal/v1/*`; token tersebut tidak dapat membuka API internal, dan token tipe portal lain ditolak.
- URL resource portal memakai pengenal publik (ULID), bukan nomor internal basis data. ULID bukan kontrol akses: otorisasi tetap dijalankan di server berdasarkan akun portal dan perusahaannya.
