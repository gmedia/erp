# Panduan: POS Ritel

Panduan ini menjelaskan pengelolaan terminal kasir POS dan audit Z-Report shift dari Back-Office ERP. Semua nominal ditampilkan dalam mata uang fungsional perusahaan dan dihitung dengan desimal presisi (bukan pembulatan float).

## Gambaran Umum

Modul POS Ritel menghubungkan tablet kasir di cabang toko dengan master data ERP: cabang, gudang, akun laci kas, pelanggan walk-in default, dan konfigurasi payment gateway. Setiap penjualan kasir terjadi di dalam satu shift. Saat shift ditutup, sistem menghitung kas yang seharusnya ada di laci, membandingkannya dengan hitungan fisik, lalu memposting jurnal selisih kas bila diperlukan.

Hak akses dipisahkan agar aman:

1. `pos.terminal.view` — melihat daftar dan detail terminal.
2. `pos.terminal.manage` — menambah, mengubah, melepas ikatan perangkat, dan menghapus terminal.
3. `pos.shift.view` — melihat daftar shift dan detail Z-Report.
4. `pos.shift.approve_variance` — menyetujui selisih kas shift yang menunggu tinjauan.
5. `pos.stock_variance.view` — melihat antrean dan detail selisih stok POS.
6. `pos.stock_variance.reconcile` — merekonsiliasi selisih stok POS.

## Mengelola Terminal POS

Terminal POS mewakili satu meja kasir fisik di cabang toko. Satu cabang dapat memiliki beberapa terminal, dan satu gudang dapat melayani beberapa terminal.

1. Buka menu **POS Ritel → Terminal POS**.
2. Klik **Tambah Terminal**.
3. Isi **Kode** unik per perusahaan (contoh format: `KSR-01`) dan **Nama** terminal.
4. Pilih **Cabang** dan **Gudang** tempat stok kasir dipotong.
5. Pilih **Akun laci kas** yang merupakan akun daun aktif pada COA yang berlaku.
6. Opsional: pilih **Pelanggan walk-in default**, **Payment gateway**, dan atur **Wajib bukti pembayaran**.
7. Atur **Kelipatan pembulatan tunai** bila toko membulatkan pecahan rupiah, lalu isi header dan footer struk bila diperlukan.
8. Simpan. Terminal baru langsung aktif kecuali Anda menonaktifkannya.

### Status Perangkat

Tablet kasir terikat ke terminal saat proses masuk aplikasi kasir berhasil. Bila tablet diganti, buka menu aksi baris terminal lalu pilih **Lepas Perangkat**. Setelah dilepas, tablet kasir berikutnya yang masuk akan terikat ke terminal tersebut. Status **Perangkat terikat** dan **Belum ada perangkat** ditampilkan pada daftar terminal.

### Menghapus Terminal

Terminal yang belum pernah dipakai dapat dihapus. Terminal yang sudah memiliki shift atau pesanan tidak dapat dihapus dan akan ditolak dengan pesan yang jelas; nonaktifkan terminal tersebut agar tidak dipakai lagi.

## Audit Shift dan Z-Report

Setiap shift kasir memiliki status **Terbuka**, **Tinjauan Penutupan**, atau **Ditutup**. Z-Report menampilkan kas awal, penjualan tunai, refund tunai, kas masuk, setor kas, beban kecil, kas yang seharusnya, kas yang dihitung, dan selisih kas.

1. Buka menu **POS Ritel → Shift POS**.
2. Gunakan pencarian nomor shift, filter status, atau filter cabang.
3. Klik baris shift untuk membuka detail Z-Report beserta daftar mutasi kas laci.
4. Periksa rincian nominal dan mutasi kas. Semua nominal berasal dari hitungan BCMath sehingga konsisten dengan jurnal.

### Menyetujui Selisih Kas

Bila selisih kas melebihi ambang persetujuan yang dikonfigurasi, shift berhenti di status **Tinjauan Penutupan**. Supervisor dengan izin `pos.shift.approve_variance` harus menyetujuinya dari Back-Office.

1. Buka detail shift berstatus **Tinjauan Penutupan**.
2. Klik **Setujui Selisih & Tutup Shift**.
3. Konfirmasi tindakan. Sistem memposting jurnal selisih kas: kekurangan kas mendebit akun selisih kurang kas dan mengkredit akun laci kas; kelebihan kas mendebit akun laci kas dan mengkredit akun selisih lebih kas.
4. Shift berubah menjadi **Ditutup** dan tidak dapat diubah lagi.

Kasir yang bersangkutan tidak boleh menyetujui shiftnya sendiri. Tombol persetujuan dinonaktifkan untuk kasir pemilik shift, dan permintaan dari kasir tersebut ditolak oleh server. Minta supervisor lain yang berizin untuk melakukan persetujuan.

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
