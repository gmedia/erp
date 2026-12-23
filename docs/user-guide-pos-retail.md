# Panduan: POS Ritel

Panduan ini menjelaskan pengelolaan terminal kasir POS, alur masuk PKCE, shift dan Z-Report, pajak ritel, serta rekonsiliasi selisih stok transaksi offline. Semua nominal ditampilkan dalam mata uang fungsional perusahaan dan dihitung dengan desimal presisi (bukan pembulatan float).

## Gambaran Umum

Modul POS Ritel menghubungkan tablet kasir di cabang toko dengan master data ERP: cabang, gudang, akun laci kas, pelanggan walk-in default, dan konfigurasi payment gateway. Setiap penjualan kasir terjadi di dalam satu shift. Saat shift ditutup, sistem menghitung kas yang seharusnya ada di laci, membandingkannya dengan hitungan fisik, lalu memposting jurnal selisih kas bila diperlukan.

Alur kerja utama:

1. Tim back-office mendaftarkan **Terminal POS** beserta cabang, gudang, akun kas laci, dan preferensi struk.
2. Kasir masuk dari tablet gerai memakai **PKCE S256**; token yang diterbitkan hanya berlaku untuk terminal tersebut.
3. Kasir membuka shift, mencatat mutasi kas laci, lalu menutup shift dengan hitungan kas fisik.
4. Transaksi Digunggung dan B2B diproses dari aplikasi kasir; jurnal penjualan, HPP, dan pajak terbentuk otomatis.
5. Supervisor meninjau **Z-Report** dan menyetujui selisih kas di atas ambang dengan aturan pemisahan tugas (*Segregation of Duties*).
6. Transaksi offline yang sempat kekurangan stok masuk antrean **selisih stok** dan diselesaikan lewat salah satu dari dua mode rekonsiliasi.

Hak akses dipisahkan agar aman:

1. `pos.operate` — mengoperasikan aplikasi kasir pada terminal yang terikat.
2. `pos.terminal.view` — melihat daftar dan detail terminal.
3. `pos.terminal.manage` — menambah, mengubah, melepas ikatan perangkat, dan menghapus terminal.
4. `pos.shift.view` — melihat daftar shift dan detail Z-Report.
5. `pos.shift.approve_variance` — menyetujui selisih kas shift yang menunggu tinjauan.
6. `pos.order.view` — melihat pesanan dan pembayaran POS.
7. `pos.order.approve_void_refund` — menyetujui void dan refund ber-SoD.
8. `pos.stock_variance.view` — melihat antrean dan detail selisih stok POS.
9. `pos.stock_variance.reconcile` — merekonsiliasi selisih stok POS.

## Mengelola Terminal POS

Terminal POS mewakili satu meja kasir fisik di cabang toko. Satu cabang dapat memiliki beberapa terminal, dan satu gudang dapat melayani beberapa terminal.

1. Buka menu **POS Ritel → Terminal POS**.
2. Klik **Tambah Terminal**.
3. Isi **Kode** unik per perusahaan (format produksi, misalnya `POS-JKT-01`) dan **Nama** terminal.
4. Pilih **Cabang** dan **Gudang** tempat stok kasir dipotong. Gudang wajib berada di cabang yang sama; kombinasi lintas cabang ditolak dengan pesan `pos.warehouse_branch_mismatch`.
5. Pilih **Akun laci kas** yang merupakan akun daun aktif pada COA yang berlaku, umumnya `11140`.
6. Opsional: pilih **Pelanggan walk-in default**, **Payment gateway**, dan atur **Wajib bukti pembayaran**.
7. Atur **Kelipatan pembulatan tunai** bila toko membulatkan pecahan rupiah, lalu isi header dan footer struk bila diperlukan.
8. Simpan. Terminal baru langsung aktif kecuali Anda menonaktifkannya.

### Status Perangkat

Tablet kasir terikat ke terminal saat proses masuk aplikasi kasir berhasil. Bila tablet diganti, buka menu aksi baris terminal lalu pilih **Lepas Perangkat**. Setelah dilepas, tablet kasir berikutnya yang masuk akan terikat ke terminal tersebut. Status **Perangkat terikat** dan **Belum ada perangkat** ditampilkan pada daftar terminal.

### Mengubah dan Menonaktifkan Terminal

- Terminal yang masih memiliki shift `open` atau `closing_review` tidak boleh dipindah cabang, dipindah gudang, atau diganti akun kas laci. Tutup shift terlebih dahulu.
- **Lepas Perangkat** memutus ikatan tablet lama dan mencabut token kasir terminal tersebut.
- Menonaktifkan terminal juga mencabut seluruh token kasir dan sesi PKCE yang belum diklaim.
- Terminal yang sudah memiliki shift atau pesanan tidak dapat dihapus; nonaktifkan saja agar jejak audit tetap utuh.

## Menyiapkan Pemetaan Akun COA

POS memakai akun COA aktif pada tanggal posting. Pastikan empat akun berikut tersedia dan bertipe benar:

| Kode | Nama akun | Tipe | Peran |
|---|---|---|---|
| `11140` | Cash on Hand - POS Register | Aset lancar | Kas laci setiap terminal |
| `21160` | POS Inventory Shortage Clearing | Liabilitas lancar | Kliring sementara selisih stok offline |
| `41850` | POS Cash Overage & Rounding Gain | Pendapatan | Selisih lebih kas dan pembulatan ke atas |
| `52220` | POS Cash Shortage & Rounding Loss | Beban | Selisih kurang kas dan pembulatan ke bawah |

Selain akun, periksa pengaturan berikut di **Pengaturan Admin → Akuntansi**:

- `pos_cash_register_default_account_id` → akun `11140`
- `pos_inventory_shortage_clearing_account_id` → akun `21160`
- `pos_cash_overage_account_id` → akun `41850`
- `pos_cash_shortage_account_id` → akun `52220`
- `pos_shift_variance_approval_threshold` → ambang nominal selisih kas yang wajib disetujui supervisor (bawaan Rp50.000)
- `payment_gateway_clearing_account_id` → akun kliring pembayaran non-tunai, umumnya `11130`
- `tax_ppn_output_default_account_id` → akun PPN keluaran, umumnya `21300`

Bila akun atau pengaturan tidak ditemukan, transaksi POS berhenti dengan pesan `pos.account_mapping_missing` atau `accounting.gl_setting_not_configured`; perbaiki pemetaan sebelum mengulang transaksi.

## Masuk dengan PKCE S256 dan Keamanan Tablet Kasir

Aplikasi kasir memakai alur **Authorization Code dengan PKCE S256** dan redirect URI yang ketat:

- Aplikasi mobile memakai skema `posclient://auth/callback`.
- Aplikasi desktop memakai loopback `http://127.0.0.1:{port}/auth/callback` sesuai RFC 8252.
- Metode `plain` ditolak. Setiap sesi hanya dapat ditukar satu kali, dan kode kedaluwarsa dalam hitungan menit.

Langkah kasir:

1. Buka aplikasi kasir dan pindai atau masukkan kode terminal.
2. Masukkan email dan kata sandi kasir, lalu kode dua faktor bila akun mengaktifkannya.
3. Aplikasi menampilkan halaman konfirmasi; kasir harus menyetujui secara eksplisit. Tidak ada pengalihan diam-diam pada tablet bersama.
4. Setelah pertukaran kode berhasil, aplikasi menerima token `pos:operate` yang terikat pada satu `pos_terminal_id`.

Aturan keamanan tablet bersama:

- Token kasir tidak dapat dipakai membuka endpoint ERP umum, back-office POS, atau unggahan dengan purpose selain `pos_payment_proof`.
- Satu perangkat hanya boleh terikat pada satu terminal. Bila tablet diganti, gunakan **Lepas Perangkat** dari back-office sebelum tablet baru masuk.
- Keluar dari aplikasi saat masih ada transaksi yang belum tersinkron memerlukan persetujuan supervisor berbeda user.
- Karyawan yang dinonaktifkan atau diterminasi langsung kehilangan akses terminal meskipun token lamanya belum kedaluwarsa.
- Seluruh permintaan pesanan dan pembayaran dibatasi perusahaan dan cabang terminal. ULID milik perusahaan atau cabang lain dijawab `404` agar tidak menjadi sarana menebak data.

## Membuka, Memutasi, dan Menutup Shift Kasir

Satu terminal hanya boleh memiliki satu shift `open` atau `closing_review` pada satu waktu.

### Membuka Shift

1. Kasir memilih **Buka Shift** dan memasukkan modal awal kas laci.
2. Bila modal awal diambil dari bank, pilih akun lawan yang sesuai. Sistem memposting `Dr 11140 / Cr akun lawan` dan mencatat mutasi kas `opening_float`.
3. Akun lawan tidak boleh sama dengan akun kas laci; kesalahan ini ditolak dengan `pos.counter_account_equals_drawer`.

### Mencatat Mutasi Kas

- **Kas masuk** menambah kas laci, misalnya setoran modal tambahan.
- **Setor kas** mengurangi kas laci, misalnya penyetoran ke brankas.
- **Beban kecil** mengurangi kas laci untuk pengeluaran kecil.
- Setiap mutasi memerlukan kunci idempotensi. Pengiriman ulang dengan kunci yang sama tidak membuat mutasi atau jurnal kedua.

### Menutup Shift dan Z-Report

1. Kasir menghitung kas fisik dan memasukkan **Kas terhitung**.
2. Sistem menghitung `kas seharusnya = modal awal + penjualan tunai - refund tunai + kas masuk - setor kas - beban kecil`.
3. Bila selisih berada di dalam ambang, shift langsung ditutup dan jurnal selisih kas diposting otomatis.
4. Bila selisih melebihi ambang, shift berhenti di status `closing_review`. Supervisor berbeda user harus menyetujui dari back-office sebelum shift menjadi `closed`.
5. Shift yang sudah `closed` tidak dapat dibuka kembali. Pengiriman ulang permintaan penutupan dengan kunci yang sama mengembalikan hasil yang sama tanpa jurnal baru.

## Audit Shift dan Z-Report

Setiap shift kasir memiliki status **Terbuka**, **Tinjauan Penutupan**, atau **Ditutup**. Z-Report menampilkan kas awal, penjualan tunai, refund tunai, kas masuk, setor kas, beban kecil, kas yang seharusnya, kas yang dihitung, dan selisih kas.

1. Buka menu **POS Ritel → Shift POS**.
2. Gunakan pencarian nomor shift, filter status, atau filter cabang.
3. Klik baris shift untuk membuka detail Z-Report beserta daftar mutasi kas laci.
4. Shift `closed` menampilkan **Z-Report**, sedangkan shift `open` atau `closing_review` menampilkan **X-Report**.
5. Periksa rincian nominal dan mutasi kas. Semua nominal berasal dari hitungan BCMath sehingga konsisten dengan jurnal.

### Menyetujui Selisih Kas

Bila selisih kas melebihi ambang persetujuan yang dikonfigurasi, shift berhenti di status **Tinjauan Penutupan**. Supervisor dengan izin `pos.shift.approve_variance` harus menyetujuinya dari Back-Office.

1. Buka detail shift berstatus **Tinjauan Penutupan**.
2. Klik **Setujui Selisih & Tutup Shift**.
3. Konfirmasi tindakan. Sistem memposting jurnal selisih kas: kekurangan kas mendebit akun selisih kurang kas `52220` dan mengkredit akun laci kas; kelebihan kas mendebit akun laci kas dan mengkredit akun selisih lebih kas `41850`.
4. Shift berubah menjadi **Ditutup** dan tidak dapat diubah lagi.

Kasir yang bersangkutan tidak boleh menyetujui shiftnya sendiri. Tombol persetujuan dinonaktifkan untuk kasir pemilik shift, dan permintaan dari kasir tersebut ditolak oleh server dengan `403 pos.variance_self_approval_forbidden`. Minta supervisor lain yang berizin untuk melakukan persetujuan.

## Pajak Ritel: Digunggung dan Faktur Pajak B2B CoreTax

POS mendukung dua perlakuan pajak yang dipilih saat transaksi:

### Digunggung (Pelanggan Ritel)

- Tidak membuat Faktur Pajak individual.
- Rincian pajak per item disimpan sebagai baris dokumen pajak untuk agregasi **Faktur Pajak Digunggung** pada ekspor CoreTax.
- Isi berkas XML-nya dan daftar periksa konsultan pajak dijelaskan di panduan **Pajak & Coretax**, bagian PPN Digunggung ritel POS.
- Bila masa pajak sudah memiliki batch Digunggung final, transaksi susulan ditandai sebagai draf pembetulan, bukan batch pertama.
- Diskon dan pembulatan dihitung proporsional agar DPP tidak pernah negatif.

### Faktur Pajak B2B

- Wajib mengisi nama lawan transaksi, **NPWP 16 digit** atau **NIK 16 digit**, dan **NITKU 22 digit**.
- Sistem menerbitkan Faktur Pajak keluaran dan menautkannya ke pesanan.
- Bila transaksi B2B baru tersinkron setelah masa pajaknya ditutup, pesanan tetap tersimpan dengan status `pending_closed_period_review` agar omzet kasir tidak hilang; Admin Pajak menindaklanjuti dari modul Pajak & Coretax.
- Refund atas pesanan B2B dapat menerbitkan **Nota Retur** yang tertaut ke Faktur Pajak asal. Refund Digunggung diselesaikan lewat pengurangan agregasi, bukan Nota Retur.

## Rekonsiliasi Selisih Stok Offline

Saat tablet kasir menyinkronkan transaksi offline dan stok fisik di gudang toko belum mencukupi, sistem tetap menerima pesanan (pendapatan tidak pernah ditolak) dan mencatat kekurangan sebagai baris antrean **Selisih Stok POS** berstatus **Menunggu Tinjauan**. HPP sementara atas kekurangan tersebut dibukukan ke akun kliring liabilitas `21160 POS Inventory Shortage Clearing`.

1. Buka menu **POS Ritel → Selisih Stok POS**.
2. Saring antrean memakai pencarian nomor pesanan/kode produk, filter status, atau filter cabang (pemilih cabang hanya muncul bagi pengguna dengan izin `view_all_branches`).
3. Setiap baris menampilkan nomor pesanan, produk (kode dan nama), gudang toko, jumlah kekurangan, biaya satuan sementara, nominal HPP sementara, mode pelacakan stok, **status pajak pesanan** (mis. *Pajak siap*, *Menunggu tinjauan periode*, *Pajak terkirim*), **jumlah bukti bayar tertunda**, dan status rekonsiliasi pesanan. Lencana bukti bayar tertunda membantu supervisor menahan rekonsiliasi sebelum bukti transfer/QRIS lengkap.
4. Klik **Rekonsiliasi** pada baris berstatus **Menunggu Tinjauan** (izin `pos.stock_variance.reconcile`). Baris yang sudah selesai tidak lagi menampilkan aksi ini.
5. Ringkasan dialog menampilkan tanggal posting efektif, waktu transaksi, status/perlakuan pajak, bukti bayar tertunda, serta penyelesai dan nomor jurnal penyelesaian bila varians sudah pernah direkonsiliasi.

### Memilih Mode Rekonsiliasi

Supervisor wajib memilih salah satu dari dua kelompok mode berikut secara eksplisit:

- **Mode Pengisian Ulang (Replenishment)** — pilih bila stok fisik masuk belakangan melalui penerimaan barang, transfer gudang, atau penyesuaian stok masuk. Sistem memotong stok gudang sebesar jumlah kekurangan (termasuk alokasi lot FEFO/FIFO atau nomor seri), lalu menutup akun kliring `21160` ke `11300 Persediaan` dan menyesuaikan selisih HPP ke `51000`.
- **Mode Diserap Opname (Stocktake-Absorbed)** — pilih bila selisih fisik sudah lebih dulu diserap oleh opname fisik sehingga saldo gudang dan akun `11300` sudah benar. Sistem **tidak** memotong stok gudang untuk kedua kalinya; hanya mereklasifikasi akun kliring `21160` ke akun selisih opname (bawaan `51000`, atau akun beban lain yang dipilih).

Catatan:

- Kolom **Catatan** opsional (maksimal 2.000 karakter) dan tersimpan bersama hasil rekonsiliasi.
- Untuk produk ber-lot, opsi **Izinkan lot kedaluwarsa** hanya aktif bila pengguna memiliki izin `product_lot.override_expired`.
- Untuk produk ber-serial pada mode pengisian ulang, nomor seri dapat diisi manual (satu per baris); bila dikosongkan sistem memilih serial berstatus tersedia secara otomatis.
- Pemilih akun lawan pada mode diserap opname hanya menampilkan akun beban sehingga akun persediaan tidak dapat dipilih.
- Status antrean: `pending_review`, `resolved_via_receipt`, `resolved_via_transfer`, `resolved_via_inbound_adjustment`, `resolved_via_stocktake`, dan `voided` (dibatalkan oleh refund retur produk).

## Pemecahan Masalah

| Pesan / gejala | Penyebab umum | Tindakan |
|---|---|---|
| `pos.terminal_access_denied` | Karyawan tidak lagi aktif, cabang tidak cocok, atau terminal nonaktif | Periksa employment dan status terminal |
| `pos.token_scope_restricted` | Token kasir dipakai di endpoint ERP umum atau unggahan purpose lain | Gunakan aplikasi kasir atau endpoint POS yang sesuai |
| `pos.shift_not_open` | Belum ada shift terbuka di terminal | Buka shift terlebih dahulu |
| `pos.shift_already_open` | Terminal masih memiliki shift `open`/`closing_review` | Tutup atau setujui shift tersebut |
| `pos.account_mapping_missing` | Akun COA efektif tidak ditemukan pada tanggal posting | Lengkapi pemetaan akun dan COA tahun berjalan |
| `pos.variance_self_approval_forbidden` | Kasir atau penutup kas mencoba menyetujui selisihnya sendiri | Minta supervisor berbeda user |
| `pos.variance_replenishment_stock_insufficient` | Stok fisik belum mencukupi saat Mode Pengisian Ulang | Terima barang terlebih dahulu, lalu ulangi rekonsiliasi |
| `pos.stock_variance_counter_account_invalid` | Akun lawan stocktake bukan akun beban daun | Pilih akun beban yang benar |
| `pos.payment_proof_required` | Terminal mewajibkan bukti bayar non-tunai | Unggah bukti atau pilih tunda unggah |
| `pos.payment_gateway_not_configured` | QRIS dinamis dipakai tanpa konfigurasi gateway aktif | Aktifkan konfigurasi gateway pada terminal |
| `pos.insufficient_online_stock` | Stok online tidak cukup untuk checkout langsung | Gunakan sinkronisasi offline atau tambah stok |

## Rekonsiliasi Selisih Stok Offline

Saat tablet kasir menyinkronkan transaksi offline dan stok fisik di gudang toko belum mencukupi, sistem tetap menerima pesanan (pendapatan tidak pernah ditolak) dan mencatat kekurangan sebagai baris antrean **Selisih Stok POS** berstatus **Menunggu Tinjauan**. HPP sementara atas kekurangan tersebut dibukukan ke akun kliring liabilitas `21160 POS Inventory Shortage Clearing`.

1. Buka menu **POS Ritel → Selisih Stok POS**.
2. Saring antrean memakai pencarian nomor pesanan/kode produk, filter status, atau filter cabang (pemilih cabang hanya muncul bagi pengguna dengan izin `view_all_branches`).
3. Setiap baris menampilkan nomor pesanan, produk (kode dan nama), gudang toko, jumlah kekurangan, biaya satuan sementara, nominal HPP sementara, mode pelacakan stok, **status pajak pesanan** (mis. *Pajak siap*, *Menunggu tinjauan periode*, *Pajak terkirim*), **jumlah bukti bayar tertunda**, dan status rekonsiliasi pesanan. Lencana bukti bayar tertunda membantu supervisor menahan rekonsiliasi sebelum bukti transfer/QRIS lengkap.
4. Klik **Rekonsiliasi** pada baris berstatus **Menunggu Tinjauan** (izin `pos.stock_variance.reconcile`). Baris yang sudah selesai tidak lagi menampilkan aksi ini.
5. Ringkasan dialog menampilkan tanggal posting efektif, waktu transaksi, status/perlakuan pajak, bukti bayar tertunda, serta penyelesai dan nomor jurnal penyelesaian bila varians sudah pernah direkonsiliasi.

### Memilih Mode Rekonsiliasi

Supervisor wajib memilih salah satu dari dua kelompok mode berikut secara eksplisit:

- **Mode Pengisian Ulang (Replenishment)** — pilih bila stok fisik masuk belakangan melalui penerimaan barang, transfer gudang, atau penyesuaian stok masuk. Sistem memotong stok gudang sebesar jumlah kekurangan (termasuk alokasi lot FEFO/FIFO atau nomor seri), lalu menutup akun kliring `21160` ke `11300 Persediaan` dan menyesuaikan selisih HPP ke `51000`.
- **Mode Diserap Opname (Stocktake-Absorbed)** — pilih bila selisih fisik sudah lebih dulu diserap oleh opname fisik sehingga saldo gudang dan akun `11300` sudah benar. Sistem **tidak** memotong stok gudang untuk kedua kalinya; hanya mereklasifikasi akun kliring `21160` ke akun selisih opname (bawaan `51000`, atau akun beban lain yang dipilih).

Catatan:

- Kolom **Catatan** opsional (maksimal 2.000 karakter) dan tersimpan bersama hasil rekonsiliasi.
- Untuk produk ber-lot, opsi **Izinkan lot kedaluwarsa** hanya aktif bila pengguna memiliki izin `product_lot.override_expired`.
- Untuk produk ber-serial pada mode pengisian ulang, nomor seri hasil pindai kasir saat offline terisi otomatis dan dapat disunting; nomor seri duplikat ditolak sebelum dikirim, dan bila dikosongkan sistem memilih serial berstatus tersedia secara otomatis.
- Pemilih akun lawan pada mode diserap opname hanya menampilkan **akun beban daun yang aktif** sehingga akun persediaan atau akun grup tidak dapat dipilih. Pilih opsi **Pakai default 51000 HPP** untuk mengembalikan pilihan ke akun bawaan.
- Endpoint rekonsiliasi memakai **ULID** varians (`POST /api/pos/stock-variances/{posStockVariance}/reconcile`); ID numerik tidak diterima pada URL publik.
## Catatan Integrasi

- Seluruh parameter URL terminal dan shift memakai ULID, bukan ID numerik.
- Daftar dan detail dibatasi oleh perusahaan aktif dan cabang yang boleh diakses pengguna.
- Jurnal selisih kas memakai tanggal posting efektif yang sadar penutupan periode fiskal.
- Mutasi kas laci (kas masuk, setor kas, beban kecil, transfer penutupan) tetap dapat diaudit dari detail shift.
- Nama perusahaan pada struk diambil dari pengaturan perusahaan, bukan ditulis di kode aplikasi.
