# Panduan: WMS Lokasi Gudang, Wave Picking, dan Pemindai Seluler

## Gambaran Umum

Panduan ini menjelaskan pengelolaan lokasi gudang berjenjang (zona, rak, bin), perencanaan
picking bergelombang (*wave*) maupun terkonsolidasi (*batch*), dokumen pick-list, sortasi ke
staging bin, serta pemindai barcode seluler untuk konfirmasi picking.

Semua fitur bersifat aditif di atas modul Persediaan yang sudah ada: pergerakan stok tetap
memakai gudang, sedangkan bin menjadi lokasi opsional yang memperjelas jalur picking.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| WMS Locations | `/wms/locations` | Kelola zona, rak, dan bin per gudang |
| Pick Waves | `/wms/pick-waves` | Buat, rilis, batalkan wave, cetak pick-list, dan buka pemindai |
| Pick List | `/wms/pick-waves/{wave}/pick-list` | Dokumen pick-list siap cetak |
| Scanner | `/wms/pick-waves/{wave}/scan` | Konfirmasi picking lewat pindai barcode di perangkat seluler |
| Bin Occupancy | `/reports/wms-bin-occupancy` | Laporan okupansi & utilisasi kapasitas bin |

Hak akses mengikuti permission `warehouse_location` dan `warehouse_pick_wave` beserta aksi
turunannya (`create`, `edit`, `delete`, `release`, `confirm_pick`, `confirm_sortation`,
`cancel`). Laporan bin memakai permission `wms_bin_occupancy_report` (baca-saja). Jika menu
tidak terlihat, minta administrator memberikan izin yang sesuai.

---

## Lokasi Gudang (Zona, Rak, Bin)

### Hierarki

1. **Zona** membagi gudang menurut fungsi: `receiving`, `storage`, `picking`, `staging`,
   `quarantine`, atau `returns`, dengan kelas suhu `ambient`, `chilled`, `frozen`, atau
   `hazmat`.
2. **Rak** berada di dalam satu zona dan dapat menyimpan batas berat.
3. **Bin** adalah lokasi terkecil tempat stok diletakkan. Bin memiliki kode, barcode
   opsional, tipe (`receiving`, `storage`, `pick_face`, `staging`, `quarantine`), kapasitas
   berat/volume/unit, serta `pick_sequence` yang menentukan urutan jalan picker.

### Mengelola Lokasi

1. Buka **Inventory → WMS Locations**.
2. Pilih gudang pada filter di atas tabel.
3. Gunakan tab **Zones**, **Racks**, atau **Bins**.
4. Tekan **Add** untuk membuat lokasi baru, atau menu aksi baris untuk **Edit**/**Delete**.
5. Isi kode yang unik per gudang. Untuk bin, isi `pick_sequence` lebih kecil bila bin harus
   dikunjungi lebih dulu.

Lokasi yang masih dipakai rak, bin, atau pergerakan stok tidak dapat dihapus; nonaktifkan
(`is_active = false`) sebagai gantinya. Bin yang tidak boleh dipicking dapat ditandai
`is_pickable = false`.

---

## Wave Picking dan Batch Picking

### Kapan memakai mode wave

- **Wave**: satu tugas picking per baris surat jalan. Cocok bila satu picker menangani
  beberapa surat jalan sekaligus dan setiap pesanan diproses terpisah.
- **Batch**: kebutuhan identik (produk, lot, dan bin yang sama) dari beberapa surat jalan
  digabung menjadi satu tugas picking. Cocok untuk gudang dengan banyak pesanan kecil;
  hasil picking lalu disortir ke staging bin per pesanan. Batch mewajibkan staging bin.

### Membuat wave

1. Buka **Inventory → Pick Waves**, tekan **Add**.
2. Pilih gudang, mode picking, dan staging bin (wajib untuk batch).
3. Centang surat jalan berstatus **draft** yang belum masuk wave aktif. Hanya baris yang
   masih memiliki sisa kuantitas yang ditampilkan.
4. Simpan. Sistem membuat nomor `WAVE-YYYY-NNNNNN` dan tugas picking yang diurutkan menurut
   `pick_sequence` bin, dengan alokasi lot FIFO/FEFO sesuai strategi produk.

Jumlah di tugas picking selalu memakai satuan stok. Surat jalan 3 dus isi 24 menjadi tugas mengambil 72 botol.

Satu baris surat jalan hanya boleh berada pada satu wave aktif. Untuk memindahkan baris ke
wave lain, batalkan wave lama terlebih dahulu.

### Status wave

| Status | Arti |
|--------|------|
| `draft` | Rencana dibuat, belum dirilis |
| `released` | Siap dieksekusi picker |
| `in_progress` | Minimal satu tugas sudah dikonfirmasi |
| `completed` | Semua tugas selesai (dan semua sortasi batch dikonfirmasi) |
| `cancelled` | Dibatalkan; baris dapat direncanakan ulang |

---

## Pick-list dan Sortasi

### Pick-list

Buka menu aksi baris **Pick List** untuk melihat dokumen siap cetak. Dokumen memuat nomor
wave, gudang, mode, status, daftar tugas terurut `pick_sequence`, bin sumber, produk, lot,
kuantitas, serta alokasi per pesanan untuk mode batch. Tombol **Print** membuka dialog cetak
peramban.

### Sortasi batch

Setelah picking batch selesai, hasil harus disortir ke staging bin per pesanan:

1. Buka **Scanner** untuk wave batch.
2. Setelah semua tugas picking dikonfirmasi, panel **Sortasi** menampilkan alokasi yang masih
   pending beserta pesanan dan staging bin tujuan.
3. Tekan **Confirm Sortation** untuk mengonfirmasi seluruh alokasi. Kuantitas tersortir boleh
   kurang dari alokasi (short sort); wave selesai setelah semua alokasi dikonfirmasi.

---

## Pemindai Barcode Seluler

Halaman scanner dirancang untuk ponsel: input besar, tombol konfirmasi menempel di bawah, dan
fokus otomatis pada input bin.

### Alur konfirmasi

1. Pindai **barcode bin** atau ketik kode bin. Nilai dicocokkan dengan `bin.barcode` atau
   `bin.code`.
2. Pindai **SKU produk** dan, bila produk berlot, **nomor lot**.
3. Periksa kuantitas terambil. Kurangi bila terjadi short pick.
4. Tekan **Confirm Pick**. Kesalahan pindai ditolak sebelum request dikirim; kesalahan
   kuantitas atau status ditampilkan dari server.

Setelah tugas terakhir dikonfirmasi, wave otomatis berstatus `completed` (mode wave) atau
menunggu sortasi (mode batch).

---

## Laporan Okupansi Bin

Laporan okupansi bin merangkum pemakaian kapasitas per gudang, zona, dan bin. Buka
**Inventory → Bin Occupancy** (`/reports/wms-bin-occupancy`).

### Kartu ringkasan

| Kartu | Arti |
|-------|------|
| Bins | Jumlah bin setelah filter |
| Empty active bins | Bin aktif tanpa stok |
| Quarantine bins | Bin bertipe karantina atau berada di zona karantina |
| Over capacity | Bin yang melebihi kapasitas unit, berat, atau volume |
| On-hand units | Total unit on-hand setelah filter |

### Kolom tabel

- **Bin**: kode bin beserta gudang/zona/rak.
- **On-hand units**: saldo `stock_movements` (masuk - keluar) per bin.
- **Unit utilization**: `on-hand / max_units × 100%`.
- **Weight / Volume**: pemakaian berat (kg) dan volume (m³) dihitung dari dimensi produk
  (`weight_kg`, `volume_m3`) dikali kuantitas, beserta persentase terhadap kapasitas bin.
- **Flags**: `Empty`, `Quarantine`, `Over capacity`, dan `Inactive`.

Utilisasi hanya tampil bila bin memiliki kapasitas dan produk memiliki dimensi. Bin tanpa
kapasitas tetap menampilkan unit on-hand tanpa persentase. Filter **Empty only** dan
**Over capacity only** membantu audit tata letak; pencarian mencocokkan kode bin, barcode,
zona, dan gudang.

Gunakan laporan ini untuk merapikan tata letak, memindahkan stok lambat dari `pick_face`,
dan merencanakan replenishment dari zona penyimpanan.

---

## Pemecahan Masalah

| Gejala | Penyebab umum | Tindakan |
|--------|---------------|----------|
| Tidak ada bin pickable | Gudang belum punya bin aktif bertipe pickable | Buat/nonaktifkan bin di WMS Locations |
| Stok tidak cukup saat membuat wave | Lot aktif tidak mencukupi atau sudah kedaluwarsa | Periksa lot, terima stok, atau gunakan lot lain |
| Baris surat jalan tidak muncul | Sudah masuk wave aktif atau status bukan draft | Batalkan wave lama atau periksa status surat jalan |
| Batch gagal dibuat | Staging bin belum dipilih | Pilih staging bin pada form wave |
| Pindai ditolak | Kode bin/SKU/lot tidak cocok dengan tugas | Periksa label dan urutan tugas |
