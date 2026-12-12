# Panduan Pengguna: Manufaktur Lanjutan (Work Center, Routing, CRP, QC, Subkontrak, dan Varians Biaya)

Panduan ini menjelaskan modul manufaktur lanjutan setelah BOM dan perintah produksi dasar: pusat kerja, routing operasi, perencanaan kapasitas, inspeksi mutu, subkontrak, dan laporan varians biaya produksi. Seluruh menu berada di grup **Manufaktur** dan **Laporan**, dan tombol yang tampil mengikuti hak akses pengguna.

> Nama perusahaan, logo, dan domain pada sistem Anda diatur di **Pengaturan**. Panduan ini tidak mengasumsikan identitas organisasi tertentu.

---

## Gambaran Umum

Manufaktur lanjutan menghubungkan tiga lapis data:

1. **Kapasitas** — pusat kerja (work center) dan routing operasi menentukan berapa jam mesin/tenaga kerja yang dibutuhkan untuk membuat satu batch.
2. **Mutu** — rencana inspeksi dan catatan hasil memastikan lot yang cacat tidak masuk stok tersedia.
3. **Biaya** — perintah produksi dan penerimaan subkontrak membentuk biaya aktual yang dibandingkan dengan biaya standar BOM + routing.

Alur kerja yang disarankan:

1. Buat pusat kerja beserta kapasitas dan tarif per jamnya.
2. Tempelkan routing operasi pada setiap baris BOM yang aktif.
3. Rilis perintah produksi; beban kapasitas otomatis muncul di CRP.
4. Catat hasil inspeksi mutu; lot yang gagal dikarantina otomatis.
5. Keluarkan komponen ke subkontraktor dan terima barang jadi beserta biaya konversinya.
6. Tinjau varians biaya produksi setiap akhir periode.

---

## Menu & Navigasi

| Menu | Rute | Fungsi |
|------|------|--------|
| Pusat Kerja | `/manufacturing/work-centers` | Master kapasitas dan tarif per jam |
| Routing BOM | `/manufacturing/bom-routings` | Operasi berurutan per baris BOM |
| CRP | `/manufacturing/crp` | Beban routing versus kapasitas tersedia |
| Inspeksi Mutu | `/manufacturing/qc-inspections` | Rencana dan catatan inspeksi |
| Pesanan Subkontrak | `/manufacturing/subcontract-orders` | Pengeluaran komponen dan penerimaan barang jadi |
| Varians Biaya Produksi | `/reports/production-cost-variance` | Biaya standar versus aktual per perintah |

---

## 1. Work Centers

Pusat kerja adalah unit kapasitas produksi (lini perakitan, mesin, atau meja finishing). Setiap pusat kerja menyimpan:

- **Kapasitas harian** (jam/hari) dan **hari kerja per minggu** (1–7).
- **Efisiensi** dalam persen; kapasitas tersedia = hari kerja × jam/hari × efisiensi.
- **Tarif setup, tarif run, dan tarif overhead per jam** yang dipakai mesin biaya standar.
- **Cabang**. Pusat kerja tanpa cabang (`branch_id` kosong) adalah **data bersama** yang terbaca semua cabang dalam perusahaan, tetapi hanya boleh diubah pengguna tanpa batasan cabang.

### Membuat pusat kerja

1. Buka **Manufaktur > Pusat Kerja**, lalu klik **Tambah Pusat Kerja**.
2. Isi **Kode** (unik per perusahaan), **Nama**, dan deskripsi bila perlu.
3. Pilih **Cabang** atau biarkan kosong untuk data bersama.
4. Isi kapasitas, hari kerja, efisiensi, dan tarif per jam. Angka desimal memakai titik (mis. `8.00`, `95.00`).
5. Klik **Simpan**. Pusat kerja langsung muncul di daftar dan dapat dipilih pada routing.

### Mengubah dan menghapus

- Gunakan menu **Aksi > Ubah** pada baris yang dituju. Perubahan tarif hanya memengaruhi perhitungan berikutnya; laporan lama tidak dihitung ulang.
- **Hapus** ditolak dengan pesan 422 bila pusat kerja masih dipakai operasi routing. Lepaskan routing terlebih dahulu.
- Pengguna yang terikat cabang hanya melihat pusat kerja cabangnya dan data bersama. Pusat kerja cabang lain menghasilkan 404 (bukan 403) agar keberadaannya tidak bocor.

---

## 2. BOM Routings

Routing menempelkan urutan operasi pada **satu baris BOM** (bukan pada header). Satu versi BOM dapat memiliki beberapa routing, satu untuk setiap komponen yang diproses.

### Membuat routing

1. Buka **Manufaktur > Routing BOM**, lalu klik **Tambah Routing**.
2. Pilih **Baris BOM** dari versi yang **aktif**. Versi draft tidak dapat dipakai.
3. Isi **Kode** dan **Nama** routing, lalu tandai **Default** bila routing ini yang dipakai mesin biaya standar.
4. Tambahkan operasi berurutan:
   - **Urutan** (0–65535, unik dalam satu routing).
   - **Pusat kerja** yang aktif dan berada dalam cakupan cabang.
   - **Nama operasi**, **menit setup**, dan **menit run per unit**.
5. Klik **Simpan**. Operasi disimpan atomik bersama routing.

### Mengubah routing

- **Aksi > Ubah** membuka form yang sama. Daftar operasi dapat ditambah, diubah, atau dihapus; urutan harus tetap unik.
- Baris BOM pada routing yang sudah ada tidak dapat dipindahkan lewat endpoint ubah (payload `bill_of_material_id` ditolak). Buat routing baru bila ingin menempel ke baris lain.
- Routing nonaktif tidak dihitung pada CRP maupun biaya standar, tetapi tetap tersimpan untuk riwayat.

---

## 3. Capacity Requirements Planning

**Capacity Requirements Planning (CRP)** membandingkan beban operasi routing dari perintah produksi yang belum selesai dengan kapasitas kalender pusat kerja.

### Membaca laporan

1. Buka **Manufaktur > CRP**.
2. Atur **tanggal mulai**, **tanggal akhir**, **cabang**, dan **pusat kerja**.
3. Tabel menampilkan per pusat kerja: jam tersedia, jam beban terencana, utilisasi, status, dan daftar perintah produksi penyumbang beban.
4. Baris dengan beban melebihi kapasitas ditandai **Kelebihan beban** beserta jam kelebihannya.

### Aturan perhitungan

- Beban dihitung dari sisa kuantitas (`quantity - quantity_completed`) × menit run per unit + menit setup, dibagi 60.
- Perintah berstatus **draf**, **dirilis**, dan **berlangsung** ikut dihitung; **selesai** dan **dibatalkan** tidak.
- Kapasitas tersedia dihitung dari hari kerja pada rentang tanggal × kapasitas harian × efisiensi.
- Rentang maksimum 366 hari. Filter di luar cakupan perusahaan/cabang menghasilkan tabel kosong (200), bukan error yang membocorkan data.

---

## 4. QC Inspections

Menu **Inspeksi Mutu** memiliki dua tab: **Rencana** dan **Inspeksi**.

### Rencana inspeksi

1. Pada tab **Rencana**, klik **Tambah Rencana**.
2. Isi **Kode**, **Nama**, dan **Tahap**: `Masuk` (incoming), `Dalam proses` (in-process), atau `Akhir` (final).
3. Batasi ke **produk** atau **kategori produk** tertentu, atau biarkan kosong untuk semua produk pada tahap tersebut.
4. Tambahkan **kriteria** checklist. Kriteria wajib harus diperiksa saat merekam hasil.
5. Aktifkan rencana. Rencana nonaktif tidak dapat dipakai untuk inspeksi baru.

### Mencatat inspeksi

1. Pada tab **Inspeksi**, klik **Tambah Inspeksi**.
2. Pilih **rencana**, **jenis sumber** (penerimaan barang atau perintah produksi), **dokumen sumber**, **produk**, dan **lot** bila ada.
3. Isi jumlah diperiksa. Jumlah lolos + gagal tidak boleh melebihi jumlah diperiksa.
4. Setelah inspeksi tersimpan berstatus **Draf**, klik **Rekam Hasil**.
5. Pilih status hasil: **Sedang Berjalan**, **Lolos**, **Gagal**, atau **Kondisional**; isi jumlah lolos/gagal dan checklist.
6. Klik **Simpan**. Status terminal (lolos/gagal/kondisional) tidak dapat diubah lagi.

### Karantina otomatis

- Inspeksi **Gagal** (atau **Kondisional** dengan jumlah gagal > 0) pada lot aktif memindahkan lot ke status **Karantina** dan mencatat riwayat disposisi.
- Inspeksi **Lolos** atas lot yang dikarantina oleh inspeksi yang sama akan melepas lot kembali ke **Aktif**.
- Riwayat disposisi bersifat append-only dan dapat dilihat melalui endpoint riwayat lot.

---

## 5. Subcontract Orders

Pesanan subkontrak mengirim komponen ke pemasok jasa produksi, lalu menerima barang jadi kembali.

### Membuat dan merilis

1. Buka **Manufaktur > Pesanan Subkontrak**, klik **Tambah Pesanan**.
2. Pilih **pemasok**, **cabang**, **BOM** (opsional), dan **perintah produksi** (opsional).
3. Tambahkan item: produk yang dikirim, jumlah, biaya satuan, dan catatan.
4. Simpan sebagai **Draf**, lalu klik **Rilis** pada menu aksi. Pesanan berubah menjadi **Dirilis**.

### Mengeluarkan komponen

1. Pada pesanan berstatus **Dirilis** atau **Sedang Berjalan**, pilih **Aksi > Keluarkan komponen**.
2. Pilih produk, gudang sumber, lot/bin bila perlu, jumlah, dan biaya satuan.
3. Simpan. Stok keluar diposting melalui ledger yang sama dengan modul persediaan; stok tidak boleh negatif.
4. Status pesanan berubah menjadi **Sedang Berjalan**.

### Menerima barang jadi

1. Pada pesanan **Sedang Berjalan**, pilih **Aksi > Terima barang jadi**.
2. Pilih gudang penerima (harus satu cabang dengan pesanan), tanggal terima, dan **biaya konversi**.
3. Isi jumlah diterima dan scrap per item. Baris dengan jumlah nol diabaikan.
4. Simpan. Sistem membuat penerimaan barang, memposting stok masuk, dan membuat jurnal **DR Persediaan Barang Jadi (11300) / CR Work in Process (11320)** sebesar biaya konversi.
5. Pesanan menjadi **Selesai** bila seluruh kuantitas sudah diterima atau discrap.

### Status pesanan

| Status | Arti | Transisi berikutnya |
|--------|------|---------------------|
| Draf | Belum dirilis | Dirilis, Dibatalkan |
| Dirilis | Menunggu pengeluaran komponen | Sedang Berjalan, Dibatalkan |
| Sedang Berjalan | Komponen sudah keluar | Selesai |
| Selesai | Seluruh kuantitas diterima | — |
| Dibatalkan | Tidak diproses | — |

Status tidak dapat diubah lewat CRUD; hanya endpoint aksi yang boleh melakukan transisi.

---

## 6. Production Cost Variance

Laporan **Varians Biaya Produksi** membandingkan biaya standar (BOM + routing) dengan biaya aktual per perintah produksi pada rentang tanggal rencana.

### Membaca laporan

1. Buka **Laporan > Varians Biaya Produksi**.
2. Atur periode, cabang, dan perintah produksi bila perlu.
3. Ringkasan menampilkan jumlah perintah, jumlah tidak menguntungkan, total biaya standar, total biaya aktual, total varians, dan persentase varians.
4. Tabel per perintah menampilkan rincian material, tenaga kerja, overhead, serta penanda **Menguntungkan** atau **Tidak menguntungkan**.

### Konvensi tanda

- Varians = **aktual − standar**.
- Nilai positif berarti **tidak menguntungkan** (biaya aktual melebihi standar).
- Nilai negatif berarti **menguntungkan** (biaya aktual di bawah standar).

### Asumsi penting

- Perintah produksi belum mencatat jam tenaga kerja langsung aktual. Karena itu biaya tenaga kerja aktual dilaporkan `0.00` dan seluruh biaya konversi yang tercatat disajikan sebagai overhead. Jangan menafsirkan varians tenaga kerja sebagai penghematan.
- Biaya material aktual diambil dari baris material yang tertaut ke mutasi stok konsumsi produksi; bila belum ada mutasi, dipakai ringkasan `material_cost` perintah.
- Perintah **draf**, **dirilis**, dan **dibatalkan** tidak masuk laporan karena belum/tidak mengonsumsi biaya.

---

## Hak Akses

| Hak akses | Kemampuan |
|-----------|-----------|
| `work_center` + `.create` / `.edit` / `.delete` | Melihat dan mengelola pusat kerja |
| `bom_routing` + `.create` / `.edit` / `.delete` | Melihat dan mengelola routing |
| `manufacturing_crp_report` | Membuka laporan CRP |
| `qc_inspection` + `.create` / `.edit` / `.delete` | Mengelola rencana dan inspeksi |
| `qc_lot_disposition` | Karantina, rilis, dan tolak lot |
| `subcontract_order` + `.create` / `.edit` / `.delete` | Mengelola pesanan subkontrak |
| `subcontract_component_issue` | Melihat riwayat pengeluaran komponen |
| `subcontract_goods_receipt` | Menerima barang jadi subkontrak |
| `production_cost_variance_report` | Membuka laporan varians |

Pengguna yang terikat cabang hanya melihat data cabangnya dan data bersama (`branch_id` kosong). Record milik perusahaan/cabang lain menghasilkan **404** pada URL ber-ULID. Pada payload tulis, `branch_id` yang menunjuk cabang lain ditolak **403** oleh guard cabang generik (pusat kerja dan pesanan subkontrak), sedangkan foreign key lain di luar cakupan ditolak **422** yang seragam (modul QC memakai `qc.scope_mismatch`) agar tidak menjadi oracle keberadaan data.

---

## Data Demo Bawaan

Setelah `migrate:fresh --seed`, data berikut tersedia dan saling terhubung:

| Data | Kode | Keterangan |
|------|------|------------|
| Pusat kerja cabang | `WC-ASSY-01`, `WC-FIN-01` | Perakitan dan finishing, terikat cabang demo |
| Pusat kerja bersama | `WC-BRS-01` | Data bersama lintas cabang |
| Routing | `RT-BOM-2026-0001` … `RT-BOM-2026-0003` | Operasi rangka, dudukan, dan perakitan akhir |
| Perintah produksi | `PRD-2026-0007` | Selesai, varians **menguntungkan** |
| Perintah produksi | `PRD-2026-0008` | Selesai, varians **tidak menguntungkan** |
| Perintah produksi | `PRD-2026-0009` | Dirilis, membentuk beban CRP |
| Rencana QC | `QCP-2026-0001`, `QCP-2026-0002` | Pemeriksaan akhir dan kedatangan bahan |
| Inspeksi QC | `QCI-2026-0001` | Lolos |
| Inspeksi QC | `QCI-2026-0002` | Gagal, lot `LOT-FG-2026-0002` dikarantina |
| Inspeksi QC | `QCI-2026-0003` | Draf, menunggu hasil produksi |
| Pesanan subkontrak | `SCO-2026-0001` | Selesai: komponen keluar, barang jadi diterima, biaya konversi terjurnal |
| Penyesuaian stok | `SA-MFG-2026-0001` | Stok awal komponen subkontrak dengan jurnal seimbang |

Seeder demo bersifat idempoten dan tidak destruktif: menjalankan ulang tidak menggandakan baris, tidak menghapus baris item perintah produksi (ID tetap stabil untuk alokasi lot dan mutasi stok), tidak menghapus operasi routing tambahan, tidak membuka kembali perintah produksi berstatus terminal, tidak menimpa status/hasil inspeksi yang sudah direkam, dan tidak merusak neraca saldo. Data ini hanya dibuat di lingkungan demo, bukan produksi.

---

## Pemecahan Masalah

| Gejala | Penyebab umum | Tindakan |
|--------|---------------|----------|
| Pusat kerja tidak muncul di routing | Pusat kerja nonaktif atau beda cabang | Aktifkan pusat kerja dan pastikan cabangnya sesuai |
| CRP kosong | Tidak ada perintah produksi berjalan/dirilis pada periode | Perlebar periode atau rilis perintah produksi |
| Tombol rekam hasil tidak muncul | Status inspeksi sudah terminal | Buat inspeksi baru untuk pemeriksaan ulang |
| Lot tidak berubah menjadi karantina | Inspeksi tidak menautkan lot | Buat inspeksi dengan `product_lot_id` lot aktif |
| Penerimaan subkontrak ditolak 422 | Gudang beda cabang, jumlah melebihi sisa, atau item bukan milik pesanan | Samakan cabang gudang dan periksa sisa kuantitas |
| Jurnal biaya konversi tidak terbentuk | Biaya konversi nol atau akun WIP belum tersedia | Isi biaya konversi > 0 dan pastikan akun 11320 aktif |
| Varians tenaga kerja selalu nol | Modul belum mencatat jam kerja langsung aktual | Gunakan kolom overhead untuk biaya konversi aktual |

---

## Terkait

- [Panduan Manufaktur, Perintah Produksi, dan MRP](user-guide-manufacturing-mrp.md)
- [Panduan WMS Lanjutan: Lot, Serial, dan Landed Cost](user-guide-wms-advanced.md)
- [Panduan Laporan Keuangan](user-guide-financial-reports.md)
