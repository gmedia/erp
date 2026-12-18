# Panduan: Perubahan Rekayasa BOM (ECO)

## Gambaran Umum

Halaman **Perubahan Rekayasa BOM (ECO)** (`/plm-eco`) mengelola *engineering change order*
untuk Bill of Materials (BOM) berversi. Setiap ECO menghubungkan versi BOM sumber ke versi
target, mencatat alasan perubahan, tanggal berlaku, serta kebijakan untuk perintah produksi
yang sedang berjalan. Perubahan baru diterapkan ke BOM setelah melewati alur persetujuan dan
transisi versi aktif dilakukan secara atomik sehingga hanya ada satu versi BOM aktif per
header.

Halaman ini menampilkan kartu ringkasan (total ECO, draf/menunggu tinjauan, disetujui
terjadwal, dan diterapkan), filter status, pencarian nomor/judul, tabel ECO, dialog
pembuatan/perubahan, serta dialog detail berisi diff versi BOM dan dampak perintah produksi.
Semua URL publik entitas memakai **ULID**, bukan ID numerik.

## Alur Singkat

1. Buka menu **Perubahan Rekayasa BOM (ECO)** (`/plm-eco`).
2. Klik **Perubahan Baru** untuk membuka dialog pembuatan ECO.
3. Pilih **Header BOM**, lalu pilih **Versi Sumber** (opsional) dan **Versi Target** yang
   berbeda. Pratinjau komponen versi target ditampilkan di dialog.
4. Isi **Judul**, **Alasan Perubahan**, **Tanggal Berlaku** (`yyyy-MM-dd`), dan
   **Kebijakan Perintah Produksi Berjalan** (`keep_snapshot` atau `hold_for_review`).
5. Tuliskan usulan penyesuaian komponen/routing pada **Usulan Penyesuaian Komponen /
   Routing**, lalu klik **Buat Perubahan**.
6. Pada baris ECO berstatus draf, pilih **Ajukan** untuk mengirim ke peninjauan.
7. Peninjau memilih **Setujui** atau **Tolak** (dengan alasan penolakan). Pengaju tidak dapat
   menyetujui ECO miliknya sendiri.
8. Setelah disetujui dan tanggal berlaku tercapai, pilih **Terapkan** untuk mengarsipkan versi
   aktif sebelumnya dan mengaktifkan versi target secara atomik.
9. Gunakan **Lihat / Diff** untuk memeriksa ringkasan, diff komponen, dan dampak perintah
   produksi berjalan.

## Akses & Izin

| Izin | Kegunaan |
|---|---|
| `plm_eco` | Membuka halaman serta membaca daftar dan detail ECO |
| `plm_eco.create` | Membuat ECO baru |
| `plm_eco.edit` | Mengubah draf ECO dan mengajukannya |
| `plm_eco.approve` | Menyetujui atau menolak ECO yang diajukan |
| `plm_eco.apply` | Menerapkan ECO yang sudah disetujui ke BOM |
| `plm_eco.delete` | Menghapus ECO yang masih berstatus draf |

Seluruh data dibatasi pada **perusahaan aktif** dan cakupan cabang pengguna. Record milik
perusahaan lain ditolak dengan `403` (`company.scope_forbidden`). BOM dan versi yang dipilih
harus berasal dari perusahaan aktif dan header BOM yang sama.

## Menu & Navigasi

| Menu | URL | Fungsi |
|---|---|---|
| Perubahan Rekayasa BOM (ECO) | `/plm-eco` | Ringkasan KPI, filter status, pencarian, tabel ECO, diff versi BOM, dan dampak produksi |

Menu hanya tampil bila pengguna memiliki salah satu izin `plm_eco*`. Setiap aksi baris
mengikuti status ECO dan izin pengguna.

## Status & Transisi

| Status | Arti | Aksi yang tersedia |
|---|---|---|
| `draft` | ECO baru dibuat dan masih dapat diubah | Lihat/Diff, Ubah, Ajukan, Hapus |
| `submitted` | ECO menunggu peninjauan | Lihat/Diff, Setujui, Tolak |
| `approved` | ECO disetujui dan menunggu tanggal berlaku | Lihat/Diff, Terapkan |
| `applied` | ECO sudah diterapkan ke BOM | Lihat/Diff |
| `rejected` | ECO ditolak saat peninjauan | Lihat/Diff |

Hanya ECO berstatus `draft` yang dapat diubah atau dihapus; permintaan lain ditolak dengan
`422` dan kode `plm_eco.not_draft`. Aksi yang tidak sesuai status menghasilkan
`plm_eco.invalid_status`. Pemisahan tugas ditegakkan saat persetujuan: pengguna yang mengajukan
ECO tidak boleh menyetujuinya sendiri (`403` `approval.self_approval_forbidden`).

## Diff Versi BOM

Dialog **Lihat / Diff** membandingkan komponen pada versi sumber (versi aktif saat ini) dengan
versi target yang diusulkan. Diff dikelompokkan menjadi:

- **Ditambahkan** — material baru yang hanya ada di versi target.
- **Dihapus** — material yang hanya ada di versi sumber.
- **Diubah** — material yang sama dengan perbedaan kuantitas, waste, satuan, urutan, atau
  catatan.
- **Tidak Berubah** — material dengan nilai identik di kedua versi.

Setiap baris menampilkan kuantitas, persentase waste, satuan, urutan, dan catatan. Angka
ditampilkan rata kanan dengan format tabular.

## Penjadwalan Tanggal Berlaku

Tanggal berlaku (`effective_date`) disimpan dalam format `yyyy-MM-dd`. ECO yang disetujui
dengan tanggal berlaku di masa depan tetap berstatus `approved` dan **tidak dapat diterapkan
lebih awal**; percobaan penerapan dini ditolak dengan `422` dan kode
`plm_eco.effective_date_in_future`. Terapkan ECO pada atau setelah tanggal berlakunya.

## Pergantian Versi BOM Atomik

Saat ECO diterapkan, sistem mengunci ECO dan header BOM dalam satu transaksi:

1. ECO wajib berstatus `approved`; jika tidak, ditolak dengan `plm_eco.not_approved`.
2. Versi target wajib memiliki minimal satu komponen; versi kosong ditolak dengan
   `manufacturing.bom_version_empty`.
3. Komponen versi target divalidasi terhadap siklus oleh `BomCycleDetector`; siklus ditolak
   dengan `422` `plm_eco.bom_cycle_detected` tanpa mengubah versi aktif sebelumnya.
4. Versi aktif sebelumnya diarsipkan dengan `effective_to` satu hari sebelum tanggal berlaku.
5. Versi target diaktifkan dengan `effective_from` sama dengan tanggal berlaku dan
   `effective_to` kosong, sehingga hanya ada **satu versi aktif** per header BOM.
6. Peristiwa domain `plm_eco.applied` dipancarkan setelah transaksi berhasil di-commit.

Kegagalan validasi tidak mengarsipkan versi aktif dan tidak mencatat dampak perintah produksi.

## Dampak Perintah Produksi Berjalan

Kebijakan `in_flight_wo_policy` menentukan disposisi yang dicatat untuk perintah produksi
berjalan pada produk jadi BOM terkait:

| Kebijakan | Arti |
|---|---|
| `keep_snapshot` | Perintah produksi berjalan tetap memakai snapshot item yang sudah ada |
| `hold_for_review` | Perintah produksi ditandai untuk ditinjau tanpa mengubah statusnya |

Saat ECO diterapkan, sistem mencatat baris pada `engineering_change_order_impacts` untuk
perintah produksi berstatus `draft`, `released`, atau `in_progress` milik perusahaan yang sama.
Status perintah produksi dan snapshot item (material, kuantitas, biaya) **tidak diubah**.
Perintah produksi yang sudah selesai tidak tercatat. Dialog detail menampilkan tab **Dampak
Produksi Berjalan** berisi nomor perintah, status, disposisi, dan catatan.

## Catatan Operasional On-Premise

- Semua nama perusahaan, domain, dan logo diambil dari konfigurasi atau pengaturan aplikasi;
  panduan ini memakai placeholder netral seperti `perusahaan.contoh`.
- Pastikan izin `plm_eco*` diberikan kepada peran yang sesuai melalui halaman Izin Akses.
- Jalankan seeder menu setelah pembaruan agar menu ECO muncul di sidebar.
- Audit perubahan ECO melalui kolom pengaju, penyetuju, waktu persetujuan, waktu penerapan,
  dan alasan penolakan pada detail ECO.
