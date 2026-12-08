# Panduan: Langganan Berulang (Paket, Langganan Pelanggan, Penagihan Berkala & Analitik MRR)

## Gambaran Umum

Modul **Langganan** mengelola layanan berulang yang ditagihkan secara berkala kepada pelanggan.
Cakupannya:

- **Paket Langganan**: katalog paket dengan interval tagih, harga, masa percobaan, dan pengaturan pajak.
- **Langganan Pelanggan**: kontrak berlangganan per pelanggan beserta siklus hidupnya (aktif, jeda, batal) dan
  perhitungan prorata saat ganti paket.
- **Penagihan Langganan**: pratinjau (dry-run), eksekusi batch penagihan, coba ulang catatan gagal, dan
  pengakuan pendapatan ditangguhkan.
- **Analitik MRR**: pendapatan berulang bulanan (MRR), tahunan (ARR), churn, dan jumlah pelanggan aktif.
- **Asisten AI**: ringkasan MRR/ARR berupa angka agregat tanpa data pelanggan.

Panduan ini memakai contoh netral (perusahaan **perusahaan.contoh**, pengguna
`penagihan@perusahaan.contoh`). Sesuaikan dengan data perusahaan Anda.

## Akses & Izin

| Permission | Kegunaan |
|---|---|
| `subscription_plan` | Melihat Paket Langganan |
| `subscription_plan.create` / `.edit` / `.delete` | Menambah, mengubah, dan menghapus paket |
| `subscription` | Melihat Langganan Pelanggan, catatan penagihan, ringkasan MRR, dan memakai Asisten AI untuk MRR |
| `subscription.create` / `.edit` / `.delete` | Mengelola langganan berstatus draf |
| `subscription.manage_lifecycle` | Mengaktifkan, menjeda, melanjutkan, membatalkan, dan mengganti paket |
| `subscription.run_billing` | Menjalankan pratinjau/eksekusi penagihan, coba ulang catatan, dan pengakuan pendapatan |
| `view_all_branches` | Melihat langganan dan analitik lintas cabang |

Pengguna yang terikat satu cabang hanya melihat langganan, catatan, dan angka MRR cabangnya sendiri.
Berikan `subscription.run_billing` kepada peran yang berbeda dari pembuat langganan agar pemisahan tugas terjaga.

## Menu & Navigasi

Grup **Subscriptions** di sidebar berisi tiga halaman:

| Menu | URL | Keterangan |
|---|---|---|
| Subscription Plans | `/subscriptions/plans` | Katalog Paket Langganan |
| Customer Subscriptions | `/subscriptions` | Daftar langganan + aksi siklus hidup |
| Subscription Billing Runs | `/subscriptions/billing-runs` | Analitik MRR, penagihan manual, riwayat catatan penagihan |

## 1. Paket Langganan

Satu paket menentukan **apa** yang ditagih dan **seberapa sering**.

| Kolom | Arti |
|---|---|
| Kode | Kode unik paket, mis. `PLN-PRO-01` |
| Nama | Nama paket yang tampil pada daftar |
| Produk | Produk berjenis langganan yang dijual |
| Interval Penagihan | Harian, mingguan, bulanan, triwulanan, semesteran, atau tahunan |
| Jumlah Interval | Kelipatan interval (mis. 2 + bulanan = dua bulanan) |
| Harga | Harga per siklus (dapat dioverride harga pelanggan/daftar harga) |
| Masa Percobaan | Jumlah hari gratis sebelum tagihan pertama |
| Grup Pajak | Aturan PPN keluaran yang dikenakan pada tagihan |
| Akun Pendapatan | Akun pendapatan (jenis pendapatan) untuk jurnal penagihan |
| Dapat diprorata | Bila aktif, ganti paket dan periode terakhir dihitung prorata hari |

Aturan penting:

- Paket yang sudah dipakai langganan **tidak dapat dihapus**; nonaktifkan agar tidak dipilih langganan baru.
- Aturan PPN **harga inklusif** tidak didukung untuk paket langganan; gunakan aturan PPN eksklusif.
- Simpan pratinjau harga (tombol pratinjau pada paket) untuk memastikan harga satuan sebelum dipakai.

## 2. Langganan Pelanggan

Nomor langganan dibuat otomatis berformat `SUB-TAHUN-NNNN` (mis. `SUB-2026-0001`).

### Siklus hidup

| Dari status | Aksi | Ke status |
|---|---|---|
| Draf, Percobaan | **Aktifkan** | Aktif |
| Aktif | **Jeda** | Dijeda |
| Dijeda | **Lanjutkan** | Aktif |
| Draf, Percobaan, Aktif, Dijeda, Menunggak | **Batalkan Langganan** | Dibatalkan |

Status lain berubah otomatis:

- **Menunggak (past due)**: langganan aktif yang punya tagihan jatuh tempo belum lunas. Kembali **Aktif** otomatis
  setelah faktur lunas.
- **Kedaluwarsa**: langganan yang melewati tanggal berakhir.

Hanya langganan **Draf** yang dapat diubah atau dihapus. Langganan yang sudah punya catatan penagihan tidak dapat dihapus.

### Ganti paket dan prorata

1. Pada baris langganan aktif pilih **Ganti Paket**.
2. Pilih paket baru, kuantitas (opsional), dan tanggal efektif di dalam siklus berjalan.
3. Pilih **Pratinjau Prorata**. Sistem menampilkan kredit sisa hari paket lama, tagihan paket baru, dan selisih bersih.
4. Pilih **Konfirmasi Ganti Paket** untuk menerapkan. Bila paket tidak dapat diprorata, harga baru berlaku mulai siklus berikutnya.

Semua angka prorata dihitung dengan presisi desimal tetap (tanpa pembulatan floating point).

## 3. Penagihan Langganan (Billing Runs)

Buka **Subscriptions > Subscription Billing Runs**. Halaman ini memuat kartu analitik, tombol **Jalankan Penagihan**,
dan tabel riwayat catatan penagihan.

### Kartu analitik

| Kartu | Arti |
|---|---|
| **MRR** | Pendapatan berulang bulanan dari langganan **Aktif** dan **Menunggak**, dinormalkan ke satu bulan (paket tahunan dibagi 12, triwulanan dibagi 3) |
| **ARR** | MRR dikali 12 |
| **Churn (30 hari)** | Langganan yang dibatalkan dalam 30 hari terakhir dibagi (langganan aktif + dijeda + dibatalkan dalam periode itu) |
| **Pelanggan Aktif** | Jumlah langganan Aktif dan Menunggak |

Langganan **Percobaan**, **Dijeda**, dan **Draf** tidak dihitung ke MRR. Bila ada beberapa mata uang, kartu utama
menampilkan IDR dan mata uang lain dicantumkan terpisah di bawah angka utama (tidak dijumlahkan lintas mata uang).
Pilih filter **Cabang** pada tabel untuk menyempitkan angka ke cabang tertentu.

### Menjalankan penagihan: pratinjau (dry-run) lalu eksekusi

1. Pilih **Jalankan Penagihan** (butuh izin `subscription.run_billing`).
2. Isi **Tanggal penagihan** (default hari ini). Semua langganan Aktif/Percobaan yang tanggal tagih berikutnya
   jatuh pada atau sebelum tanggal ini dianggap jatuh tempo.
3. Pilih **Pratinjau (Dry-Run)**. Sistem menampilkan jumlah langganan jatuh tempo, estimasi DPP, pajak, total, dan daftar
   per langganan. Pratinjau **tidak menulis apa pun**. Langganan yang tidak dapat ditagih ditandai beserta alasannya.
4. Opsional centang **Jalankan lewat antrean latar belakang** untuk batch besar.
5. Pilih **Jalankan Batch Penagihan**, lalu konfirmasi pada dialog **Jalankan batch penagihan?**.

Hasilnya:

- Mode langsung menampilkan ringkasan: dibuat, sudah ada, gagal.
- Mode antrean menampilkan pemberitahuan bahwa batch diproses di latar belakang.
- Setiap periode ditagih **tepat sekali**. Menjalankan ulang tanggal yang sama tidak menerbitkan faktur ganda.
- Satu langganan yang bermasalah tidak menghentikan batch; kegagalannya dicatat dan dapat dicoba ulang.

Faktur yang terbit mengikuti pengaturan langganan: bila **Posting faktur otomatis** aktif, faktur langsung berstatus
terkirim dan jurnalnya terbentuk; bila tidak, faktur tetap draf untuk ditinjau. PPN keluaran dan Faktur Pajak draf
mengikuti grup pajak paket serta status PKP pelanggan.

### Riwayat catatan penagihan

Tabel memakai 15 baris per halaman dan dapat difilter berdasarkan status:

| Status | Arti |
|---|---|
| Menunggu | Faktur terbit, belum lunas |
| Gagal | Periode gagal ditagih (belum ada faktur); pesan galat tampil pada baris |
| Dibayar | Faktur lunas |
| Jatuh Tempo | Faktur melewati jatuh tempo dan belum lunas |
| Dibatalkan | Faktur dibatalkan |

Kolom **Faktur** berisi nomor faktur pelanggan. Klik untuk membuka halaman **Faktur Pelanggan** yang sudah
terfilter pada nomor tersebut.

### Coba ulang catatan gagal

Pada baris berstatus **Gagal**, buka menu aksi lalu pilih **Coba Ulang Catatan Gagal** dan konfirmasi. Coba ulang hanya
dapat dilakukan bila langganan masih Aktif/Percobaan dan periodenya masih periode tagih berikutnya. Penyebab umum
kegagalan: tahun fiskal belum dibuka untuk tanggal tagih, akun pendapatan belum diatur, atau aturan pajak tidak valid.
Perbaiki penyebabnya terlebih dahulu, lalu coba ulang.

### Pendapatan ditangguhkan (deferred revenue)

Untuk langganan yang menagih **di muka** (mis. paket tahunan) dengan opsi **Akui pendapatan ditangguhkan** aktif,
penagihan membentuk jadwal pengakuan bulanan:

1. Saat faktur terbit, nilai tagihan dicatat ke **Pendapatan Diterima di Muka** (akun `21310`), bukan langsung ke pendapatan.
2. Setiap akhir bulan, pengakuan memindahkan porsi bulan tersebut: **Debit `21310` / Kredit `41200` Pendapatan Langganan**.
3. Pengakuan bersifat idempoten (jadwal yang sudah diakui tidak diproses ulang) dan dicatat pada jurnal akhir bulan terkait.
4. Bila faktur dibatalkan, jadwal yang belum diakui ikut dibatalkan; yang sudah diakui tetap.

Akun pendapatan dan akun pendapatan ditangguhkan diatur oleh akuntan pada pengaturan akuntansi. Pengakuan pada
periode yang sudah ditutup akan gagal untuk baris itu saja dan dilaporkan.

## 4. Bertanya kepada Asisten AI

Asisten AI dapat meringkas langganan, misalnya: *"Berapa MRR langganan kita bulan ini?"* atau *"Berapa tingkat churn
dan tagihan langganan yang jatuh tempo?"*

Asisten hanya mengembalikan **angka agregat**: MRR dan ARR per mata uang, jumlah langganan per status, churn 30 hari,
serta total tagihan gagal/menunggu/jatuh tempo per mata uang. Asisten **tidak** menampilkan nama pelanggan, email,
telepon, NPWP, nomor langganan, atau nomor faktur, dan mengikuti batas cabang Anda. Fitur ini butuh izin `subscription`.
Asisten juga dapat memberi tautan ke halaman **Penagihan Langganan** dan **Langganan Pelanggan**.

## Tips & Pemecahan Masalah

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Menu **Subscription Billing Runs** tidak muncul | Belum memiliki izin `subscription` | Minta administrator menambahkan izin pada peran Anda |
| Tombol **Jalankan Penagihan** tidak ada | Belum memiliki izin `subscription.run_billing` | Minta izin tersebut |
| Pratinjau menampilkan 0 langganan | Tidak ada langganan Aktif/Percobaan yang jatuh tempo pada tanggal itu | Ubah tanggal penagihan atau periksa status langganan |
| Catatan berstatus **Gagal** | Tahun fiskal, akun pendapatan, atau aturan pajak bermasalah | Perbaiki penyebab pada pesan galat, lalu **Coba Ulang Catatan Gagal** |
| Coba ulang ditolak | Periode sudah ditagih, atau langganan tidak lagi Aktif/Percobaan | Muat ulang halaman dan periksa status langganan |
| MRR terasa lebih kecil dari dugaan | Langganan Percobaan, Dijeda, atau Draf tidak dihitung | Aktifkan langganan terkait |
| Angka cabang berbeda dengan pusat | Akun Anda terbatas pada satu cabang | Normal; angka hanya mencakup cabang Anda |
| Pengakuan pendapatan gagal pada satu bulan | Periode fiskal tertutup | Hubungi akuntan untuk membuka periode atau menjurnal manual |
