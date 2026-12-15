# Panduan: CRM (Prospek & Peluang)

## Gambaran Umum

Modul CRM membantu tim penjualan mengelola calon pelanggan dari tahap pertama hingga menjadi penawaran penjualan. Alurnya:

1. **Prospek (Lead)** — catatan calon pelanggan yang baru dihubungi atau didapat dari rujukan, pameran, atau situs web.
2. **Konversi Prospek** — prospek yang sudah layak diubah menjadi pelanggan, dan opsional sekaligus dibuatkan peluang.
3. **Peluang (Opportunity)** — kesepakatan yang dipantau tahap demi tahap, dari kualifikasi sampai menang atau kalah.
4. **Linimasa Aktivitas** — catatan telepon, pertemuan, email, dan tugas tindak lanjut untuk prospek dan peluang.
5. **Penawaran Penjualan** — dibuat dari peluang dengan satu klik.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Prospek | `/crm-leads` | Kelola prospek, konversi ke pelanggan, dan linimasa aktivitas |
| Peluang | `/crm-opportunities` | Pantau peluang dalam tampilan Daftar atau Kanban |
| Penawaran Penjualan | `/sales-quotations` | Tujuan tautan setelah membuat penawaran dari peluang |

Menu CRM tampil bila pengguna memiliki izin `crm_lead` atau `crm_opportunity`. Tombol aksi hanya tampil bila izin terkait tersedia (mis. `crm_lead.create`, `crm_lead.convert`, `crm_opportunity.convert`, `sales_quotation.create`).

---

## 1. Mengelola Prospek

### 1.1 Melihat Daftar Prospek

Halaman **Prospek** menampilkan daftar prospek dengan kolom:

| Kolom | Penjelasan |
|-------|------------|
| No. Prospek | Nomor prospek, dibuat otomatis oleh sistem |
| Perusahaan | Nama perusahaan calon pelanggan |
| Narahubung | Nama orang yang dihubungi |
| Sumber | Rujukan, Situs Web, Pameran, Panggilan Dingin, atau Lainnya |
| Status | Baru, Sudah Dihubungi, Terkualifikasi, Tidak Terkualifikasi, atau Sudah Dikonversi |
| Estimasi Nilai | Perkiraan nilai kesepakatan dengan mata uang prospek |

Di layar ponsel, setiap prospek ditampilkan sebagai kartu dengan informasi yang sama.

### 1.2 Filter dan Pencarian

1. **Pencarian** — ketik nomor prospek, nama perusahaan, atau narahubung.
2. **Status** — pilih satu status untuk menyaring daftar.
3. **Sumber** — pilih satu sumber prospek.

### 1.3 Menambah Prospek

1. Buka halaman **Prospek** (`/crm-leads`).
2. Klik **Tambah Prospek**.
3. Isi data berikut:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Cabang | Cabang yang menangani prospek | Ya |
| Penanggung Jawab | Karyawan yang memegang prospek | Tidak |
| Sumber | Asal prospek | Ya |
| Nama Perusahaan | Nama perusahaan calon pelanggan | Ya |
| Narahubung | Nama orang yang dihubungi | Ya |
| Email | Alamat email narahubung | Tidak |
| Telepon | Nomor telepon narahubung | Tidak |
| Estimasi Nilai | Perkiraan nilai kesepakatan (angka, dua desimal) | Ya |
| Mata Uang | Kode mata uang tiga huruf, mis. `IDR` | Ya |
| Alamat | Alamat calon pelanggan | Tidak |
| Catatan | Catatan bebas | Tidak |

4. Klik **Simpan**.

### 1.4 Mengubah atau Menghapus Prospek

- Klik menu **⋯** pada baris prospek, lalu pilih **Edit** untuk mengubah data.
- Prospek yang sudah dikonversi **tidak dapat diubah maupun dihapus**.
- Hapus prospek yang salah input melalui menu **⋯ → Hapus**. Konfirmasi dialog sebelum data dihapus.

---

## 2. Konversi Prospek

Konversi mengubah prospek yang sudah layak menjadi pelanggan. Prospek yang berstatus **Tidak Terkualifikasi** tidak dapat dikonversi.

1. Pada baris prospek, pilih **⋯ → Konversi Prospek**.
2. Pilih salah satu cara:
   - **Buat pelanggan baru** (default) — pelanggan dibuat dari data prospek. Prospek harus memiliki email agar pelanggan dapat dibuat.
   - **Tautkan ke pelanggan yang sudah ada** — centang *Tautkan ke pelanggan yang sudah ada*, lalu pilih pelanggan dari daftar. Pilihan ini berguna bila perusahaan sudah terdaftar sebagai pelanggan.
3. Centang **Sekaligus buat peluang** bila ingin langsung memantau kesepakatannya. Isi **Judul Peluang** dan **Nilai Perkiraan** (default mengikuti data prospek).
4. Klik **Konversi Prospek**.

Setelah berhasil, status prospek berubah menjadi **Sudah Dikonversi** dan muncul notifikasi. Bila peluang ikut dibuat, notifikasi memuat tautan **Buka peluang** menuju halaman Peluang.

---

## 3. Mengelola Peluang

Halaman **Peluang** (`/crm-opportunities`) menampilkan ringkasan pipeline di bagian atas:

| Kartu | Arti |
|-------|------|
| Peluang Terbuka | Jumlah peluang yang masih berjalan |
| Nilai Pipeline Terbuka | Total nilai perkiraan peluang yang masih terbuka |
| Nilai Tertimbang | Nilai pipeline dikali probabilitas masing-masing peluang |
| Tingkat Menang | Persentase peluang menang dibanding seluruh peluang yang sudah ditutup (menang + kalah) |

### 3.1 Tahap Peluang

| Tahap | Keterangan |
|-------|------------|
| Kualifikasi | Peluang baru, minat dan anggaran sedang diverifikasi |
| Analisis Kebutuhan | Kebutuhan pelanggan sedang digali |
| Proposal | Proposal atau penawaran sudah dikirim |
| Negosiasi | Harga, termin, dan ruang lingkup sedang dinegosiasikan |
| Menang | Peluang berhasil dimenangkan (tahap akhir) |
| Kalah | Peluang tidak berhasil (tahap akhir) |

Tahap berpindah berurutan: dari Kualifikasi ke Analisis Kebutuhan, lalu Proposal, Negosiasi, dan terakhir Menang atau Kalah. Tahap Kalah dapat dipilih dari tahap aktif mana pun.

### 3.2 Tampilan Daftar

1. Pilih tab **Daftar** di atas halaman.
2. Gunakan pencarian, filter **Tahap**, atau **Status** (Terbuka, Menang, Kalah).
3. Kolom nilai ditampilkan dengan format mata uang dan probabilitas dalam persen.
4. Menu **⋯** pada baris berisi **Ubah**, **Hapus**, **Linimasa Aktivitas**, dan **Buat Penawaran Penjualan** (bila diizinkan dan peluang masih terbuka).

### 3.3 Tampilan Kanban

1. Pilih tab **Kanban**.
2. Setiap kolom mewakili satu tahap. Kartu peluang menampilkan nomor, judul, pelanggan atau perusahaan, nilai, dan probabilitas.
3. Pada kartu, klik tombol tahap berikutnya untuk memindahkan peluang. Tombol yang tampil hanya tahap berikutnya yang sah.
4. Untuk memindahkan peluang ke **Kalah**, isi **Alasan Kalah** terlebih dahulu. Tombol konfirmasi aktif setelah alasan diisi.
5. Klik **Linimasa Aktivitas** pada kartu untuk melihat dan menambah aktivitas.

### 3.4 Menambah dan Mengubah Peluang

1. Klik **Tambah Peluang** (atau **Ubah** pada tampilan Daftar).
2. Isi data:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Cabang | Cabang peluang (hanya saat menambah) | Ya |
| Judul Peluang | Nama singkat kesepakatan | Ya |
| Pelanggan | Pelanggan terkait (opsional bila belum menjadi pelanggan) | Tidak |
| Penanggung Jawab | Karyawan yang memegang peluang | Tidak |
| Nilai Perkiraan | Nilai kesepakatan (angka, dua desimal) | Tidak |
| Probabilitas (%) | Peluang menang, 0 sampai 100, bilangan bulat | Tidak |
| Mata Uang | Kode mata uang tiga huruf | Tidak |
| Tanggal Perkiraan Tutup | Tanggal target kesepakatan selesai | Tidak |
| Catatan | Catatan bebas | Tidak |

Tahap tidak diubah lewat formulir ini; gunakan tombol tahap pada tampilan Kanban.

---

## 4. Linimasa Aktivitas

Linimasa aktivitas dapat dibuka dari prospek maupun peluang. Setiap baris menampilkan jenis aktivitas (Telepon, Pertemuan, Email, atau Tugas), status, judul, tanggal terjadwal, dan penanggung jawab.

### 4.1 Menambah Aktivitas

1. Buka **Linimasa Aktivitas** dari baris prospek atau peluang.
2. Klik **Tambah Aktivitas**.
3. Isi jenis aktivitas, **Judul** (wajib), **Deskripsi** (opsional), dan **Tanggal Terjadwal** (opsional).
4. Klik **Simpan**.

### 4.2 Menandai Selesai

Aktivitas berstatus **Direncanakan** memiliki tombol **Tandai Selesai**. Setelah ditandai, tanggal selesai tercatat dan tombol tidak lagi tampil. Aktivitas yang dibatalkan tidak dapat diselesaikan.

---

## 5. Membuat Penawaran Penjualan dari Peluang

Penawaran dapat dibuat langsung dari peluang tanpa mengisi ulang data.

1. Pada baris peluang di tampilan Daftar, pilih **⋯ → Buat Penawaran Penjualan**. Menu ini hanya tampil untuk peluang berstatus **Terbuka** yang belum memiliki penawaran.
2. Periksa ringkasan peluang (judul dan nilai) pada dialog.
3. Isi **Tanggal Penawaran** (default hari ini) dan **Berlaku Sampai** (opsional; bila kosong, sistem menetapkan jangka waktu standar).
4. Klik **Buat Penawaran Penjualan**.

Setelah berhasil, notifikasi menampilkan nomor penawaran dan tautan **Buka penawaran penjualan**. Penawaran yang dibuat berstatus draf di modul Penawaran Penjualan.

> **Catatan:** Dari dialog 1-klik, penawaran dibuat dengan satu baris item yang mengambil judul dan nilai peluang. Untuk menambah atau menyesuaikan item, produk, harga, dan pajak, buka penawaran di modul **Penawaran Penjualan** lalu ubah item di sana.

---

## 6. Kotak Masuk Omnichannel

Halaman **Kotak Masuk Omnichannel** (`/crm/inbox`) menampilkan percakapan WhatsApp dan email dalam satu daftar. Gunakan filter status, kanal, penanggung jawab, dan pencarian untuk menemukan percakapan.

1. Pilih percakapan pada panel kiri untuk membuka utas pesan masuk dan keluar.
2. Tulis balasan pada kotak balasan lalu klik **Kirim Balasan**. Lampiran balasan hanya diterima sebagai token chunk upload ber-purpose `omnichannel_attachment`; path/file lokal server dari klien ditolak (422) dan berkas dipromosikan ke disk privat.
3. Ubah status percakapan (**Terbuka**, **Menunggu**, **Ditutup**) atau penanggung jawab melalui kontrol di kepala utas. Penanggung jawab harus berada pada perusahaan dan cabang yang sama dengan percakapan.
4. Klik **Tautkan Data CRM** untuk menghubungkan percakapan dengan prospek, peluang, atau pelanggan pada perusahaan dan cabang yang sama.
5. Metadata email (mis. `to`, `cc`, `subject`, `message_id`) dipseudonimkan sebelum disimpan dan saat ditampilkan lewat API.

---

## 7. Kanal Omnichannel

Halaman **Kanal Omnichannel** (`/settings/omnichannel-channels`) mengelola koneksi WhatsApp dan email yang dipakai kotak masuk.

1. Klik **Tambah Kanal**, isi nama, pilih tipe kanal, lalu lengkapi konfigurasi khusus tipe tersebut.
2. Untuk WhatsApp, isi **Phone Number ID**, **Access Token**, **App Secret**, **Verify Token**, dan **Versi API**. Kanal WhatsApp aktif wajib memiliki **App Secret** (minimal 8 karakter); webhook POST hanya diterima dengan tanda tangan `X-Hub-Signature-256` yang valid, sedangkan verifikasi `hub.mode`/`hub.challenge` hanya untuk GET. Override `base_url` per kanal ditolak; pengiriman selalu memakai base URL resmi yang dikonfigurasi instalasi.
3. Untuk Email, pilih penyedia (SMTP/IMAP), isi alamat pengirim, dan lengkapi kredensial webhook serta server. Kanal email aktif wajib memiliki **Webhook Secret** (minimal 8 karakter) atau **Verify Token**; bila keduanya ada, HMAC body lebih diutamakan untuk POST. Webhook ditolak bila rahasia/token tidak dikonfigurasi atau tidak valid.
4. Kredensial yang tersimpan tidak pernah ditampilkan; biarkan kolom kredensial kosong saat mengubah kanal untuk mempertahankan nilai lama. Nilai config sensitif (termasuk `key`/`*_key`) tidak pernah dikembalikan API.
5. Gunakan aksi **Uji Koneksi** untuk memeriksa koneksi kanal dan **Hapus** untuk menghapus kanal beserta percakapannya.

---

## 8. Kunjungan Field Sales

Halaman **Kunjungan Field Sales** (`/field-sales/visits`) mencatat kunjungan sales lapangan dengan koordinat GPS, persetujuan lokasi, foto, dan linimasa aktivitas. Panduan lengkap (termasuk consent & retensi UU PDP, izin, filter, dan pemecahan masalah): [Panduan Kunjungan Field Sales](./user-guide-field-sales.md).

1. Gunakan filter status, sales, pelanggan, dan rentang tanggal untuk menemukan kunjungan.
2. Klik **Check-in Baru**, pilih pelanggan atau prospek (opsional), isi tujuan dan catatan, lalu ambil lokasi lewat tombol **Ambil Lokasi Saat Ini** atau masukkan lintang/bujur secara manual.
3. Centang persetujuan lokasi, lalu klik **Check-in**.
4. Buka **Detail** pada baris kunjungan untuk melihat linimasa check-in/check-out dan galeri foto. Unggah foto lewat tombol **Pilih Foto** lalu **Lampirkan Foto**.
5. Untuk menutup kunjungan, pilih **Check-out**, konfirmasi koordinat, lalu simpan. Gunakan **Batalkan Kunjungan** dengan alasan untuk membatalkan kunjungan yang belum selesai.

---

## Hak Akses Ringkas

| Tindakan | Izin |
|----------|------|
| Melihat prospek & peluang | `crm_lead`, `crm_opportunity` |
| Menambah prospek | `crm_lead.create` |
| Mengubah prospek | `crm_lead.edit` |
| Menghapus prospek | `crm_lead.delete` |
| Mengonversi prospek | `crm_lead.convert` |
| Menambah peluang | `crm_opportunity.create` |
| Mengubah & memindahkan tahap peluang | `crm_opportunity.edit` |
| Menghapus peluang | `crm_opportunity.delete` |
| Membuat penawaran dari peluang | `crm_opportunity.convert` dan `sales_quotation.create` |
| Melihat, menambah, menyelesaikan aktivitas | `crm_activity` dan `crm_activity.create` / `crm_activity.edit` |
| Melihat kotak masuk & kanal omnichannel | `omnichannel_inbox` |
| Mengirim balasan, menautkan CRM, mengubah percakapan | `omnichannel_inbox.create` / `omnichannel_inbox.edit` |
| Menambah, mengubah, menguji, menghapus kanal | `omnichannel_inbox.create` / `omnichannel_inbox.edit` / `omnichannel_inbox.delete` |
| Melihat kunjungan field sales | `field_sales_visit` |
| Check-in kunjungan field sales | `field_sales_visit.create` |
| Check-out, membatalkan, dan melampirkan foto kunjungan | `field_sales_visit.edit` |
