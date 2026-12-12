# Panduan Pengguna: Manufaktur Lanjutan

Panduan ini menjelaskan modul manufaktur lanjutan: pusat kerja, routing BOM, perencanaan kebutuhan kapasitas (CRP), inspeksi mutu, pesanan subkontrak, dan laporan varians biaya produksi. Seluruh menu operasional berada di grup **Manufaktur**; laporan varians berada di grup **Laporan**.

Menu dan tombol yang tampil mengikuti hak akses Anda. Bila tombol tambah, ubah, atau hapus tidak aktif, artinya peran Anda tidak memiliki izin terkait. Hubungi administrator untuk penyesuaian izin.

---

## Work Centers

Menu: **Manufaktur > Work Centers**.

Pusat kerja mewakili mesin, lini, atau area kerja yang mengerjakan operasi produksi. Data ini menjadi dasar perhitungan beban kapasitas pada CRP.

- **Kode** unik dan **nama** wajib diisi.
- **Cabang** bersifat opsional. Pusat kerja tanpa cabang adalah data bersama yang terbaca oleh semua cabang.
- **Kapasitas jam per hari**, **hari kerja per minggu**, dan **efisiensi (%)** menentukan jam tersedia. Contoh: kapasitas 8 jam, 5 hari kerja, efisiensi 100% menghasilkan 40 jam tersedia per minggu.
- **Tarif setup per jam**, **tarif run per jam**, dan **tarif overhead per jam** dipakai untuk menghitung biaya standar routing.
- Pusat kerja nonaktif tidak dihitung pada CRP dan tidak dapat dipakai untuk routing baru.

### Membuat dan mengubah pusat kerja

1. Klik **Tambah Pusat Kerja**.
2. Isi kode, nama, kapasitas, hari kerja, dan efisiensi. Lengkapi cabang serta tarif bila diperlukan.
3. Simpan. Pusat kerja baru langsung aktif kecuali Anda mematikan sakelar **Aktif**.
4. Untuk mengubah, buka **Aksi > Ubah** pada baris yang dituju. Untuk menghapus, pilih **Aksi > Hapus**; pusat kerja yang sudah dipakai routing tidak dapat dihapus.

Izin: `work_center`, `work_center.create`, `work_center.edit`, `work_center.delete`.

---

## BOM Routings

Menu: **Manufaktur > BOM Routings**.

Routing menghubungkan baris BOM pada **versi aktif** dengan urutan operasi produksi. Satu baris BOM dapat memiliki beberapa routing, tetapi hanya satu yang ditandai **Default**. Routing default dipakai lebih dulu saat CRP menghitung beban kapasitas.

Setiap operasi memiliki:

- **Urutan** pengerjaan.
- **Pusat kerja** yang mengerjakan.
- **Nama operasi**, misalnya pemotongan, perakitan, atau pengecatan.
- **Setup (menit)** dan **run (menit per unit)** sebagai dasar beban kapasitas dan biaya standar.

### Membuat dan mengubah routing

1. Klik **Tambah Routing BOM**.
2. Isi kode dan nama, lalu pilih **baris BOM** dari versi aktif. Bila belum ada baris BOM pada versi aktif, form akan menampilkan pesan dan routing belum dapat disimpan.
3. Tambahkan operasi dengan tombol **Tambah operasi**, lalu atur urutan, pusat kerja, nama operasi, setup, dan run per unit.
4. Tandai **Default** bila routing ini menjadi acuan utama, dan biarkan **Aktif** menyala agar dihitung pada CRP.
5. Simpan. Saat routing diubah, seluruh daftar operasi diganti dengan isi form terbaru.

Routing nonaktif tidak dihitung pada CRP. Routing yang sudah dipakai perhitungan produksi tidak dapat dihapus.

Izin: `bom_routing`, `bom_routing.create`, `bom_routing.edit`, `bom_routing.delete`.

---

## Capacity Requirements Planning

Menu: **Manufaktur > Capacity Requirements Planning (CRP)**.

CRP membandingkan beban operasi terencana dari routing dengan kapasitas pusat kerja pada periode yang dipilih. Halaman menampilkan ringkasan pusat kerja, jam tersedia, jam beban terencana, utilisasi, jam kelebihan, dan status.

- **Dalam kapasitas** berarti beban tidak melebihi jam tersedia.
- **Kelebihan beban** berarti beban melebihi kapasitas; kolom **Jam kelebihan** menunjukkan selisihnya.
- Daftar **Perintah produksi** menunjukkan dokumen yang membentuk beban tersebut.

Pilih periode tanggal untuk mengubah cakupan perhitungan. Bila tabel kosong, pastikan sudah ada pusat kerja aktif, routing aktif dengan operasi, dan perintah produksi terencana pada periode tersebut.

Izin: `manufacturing_crp_report` (baca saja).

---

## QC Inspections

Menu: **Manufaktur > QC Inspections**.

Halaman ini memiliki dua tab: **Rencana** dan **Inspeksi**.

### Rencana inspeksi

Rencana menentukan apa yang diperiksa pada tahap tertentu.

- **Kode rencana** dan **nama** wajib diisi.
- **Tahap** dapat berupa **Masuk** (incoming), **Dalam proses** (in-process), atau **Akhir** (final).
- Rencana dapat dibatasi ke **produk** atau **kategori** tertentu; biarkan kosong untuk semua produk.
- **Kriteria** berisi daftar pemeriksaan. Setiap kriteria memiliki label, catatan opsional, dan penanda **Wajib**.
- Rencana nonaktif tidak dapat dipakai untuk inspeksi baru.

### Inspeksi dan perekaman hasil

1. Buka tab **Inspeksi**, lalu klik **Tambah Inspeksi**.
2. Pilih rencana (opsional), jenis sumber (**Penerimaan barang** atau **Perintah produksi**), dokumen sumber, produk, dan lot bila ada.
3. Isi jumlah diperiksa, jumlah lolos, dan jumlah gagal. Jumlah lolos + gagal tidak boleh melebihi jumlah diperiksa.
4. Simpan, lalu gunakan **Rekam Hasil** untuk mengisi checklist kriteria: **Lolos**, **Gagal**, atau **Tidak berlaku**, beserta catatan.
5. Status inspeksi mengikuti hasil: **Draf**, **Berlangsung**, **Lolos**, **Gagal**, atau **Kondisional**. Status terminal tidak dapat diubah lagi.

Disposisi lot (karantina, rilis, atau tolak) diatur terpisah melalui izin `qc_lot_disposition`.

Izin: `qc_inspection`, `qc_inspection.create`, `qc_inspection.edit`, `qc_inspection.delete`.

---

## Subcontract Orders

Menu: **Manufaktur > Subcontract Orders**.

Pesanan subkontrak mengirim komponen ke pemasok untuk dikerjakan, lalu menerima barang jadi kembali. Nomor pesanan dibuat otomatis dengan format `SCO-YYYY-XXXXXX` bila dikosongkan.

### Membuat pesanan

1. Klik **Tambah Pesanan**.
2. Pilih **pemasok** dan **cabang**. BOM dan perintah produksi bersifat opsional sebagai acuan.
3. Isi **jatuh tempo** dan catatan bila perlu.
4. Tambahkan **item**: produk, jumlah dikirim, biaya satuan, dan catatan item. Pesanan tanpa item tidak dapat dirilis.
5. Simpan. Pesanan baru berstatus **Draf** dan masih dapat diubah atau dihapus.

### Alur status

| Status | Arti | Tindakan berikutnya |
|---|---|---|
| Draf | Pesanan disiapkan | Rilis, ubah, hapus, batalkan |
| Dirilis | Komponen siap dikeluarkan | Keluarkan komponen, batalkan |
| Berlangsung | Komponen sudah dikeluarkan | Terima barang jadi |
| Selesai | Barang jadi sudah diterima | - |
| Dibatalkan | Pesanan dihentikan | - |

- **Rilis** mengubah status Draf menjadi Dirilis.
- **Keluarkan komponen** mencatat pengeluaran komponen beserta gudang sumber dan tanggal keluar; status menjadi Berlangsung.
- **Terima barang jadi** mencatat jumlah diterima, scrap, gudang, dan biaya konversi; setelah seluruh penerimaan selesai status menjadi Selesai.
- **Batalkan** hanya tersedia untuk pesanan berstatus Draf atau Dirilis.

Izin: `subcontract_order` beserta turunannya, ditambah `subcontract_component_issue` untuk pengeluaran komponen dan `subcontract_goods_receipt` untuk penerimaan barang jadi.

---

## Production Cost Variance

Menu: **Laporan > Production Cost Variance**.

Laporan ini membandingkan biaya produksi **standar** dan **aktual** per perintah produksi pada periode yang dipilih.

- Kolom **Rencana** dan **Aktual** menunjukkan kuantitas, sedangkan **Standar**, **Aktual**, dan **Varians** menunjukkan biaya.
- Varians diberi penanda **Tidak menguntungkan** bila biaya aktual melebihi standar, atau **Menguntungkan** bila sebaliknya.
- Ringkasan atas menampilkan jumlah perintah, jumlah varians tidak menguntungkan, total biaya standar, total biaya aktual, total varians, dan persentase varians.
- Perintah produksi belum mencatat jam tenaga kerja langsung aktual, sehingga biaya tenaga kerja aktual dilaporkan 0 dan seluruh biaya konversi tercatat sebagai overhead. Asumsi ini ditampilkan di halaman laporan.

Laporan hanya menampilkan perintah produksi berjalan atau selesai pada periode tersebut. Bila tabel kosong, pilih periode lain atau pastikan sudah ada perintah produksi yang sesuai.

Izin: `production_cost_variance_report` (baca saja).
