# Panduan Pengguna: Business Health Check

Business Health Check (BHC) adalah diagnosis kesehatan bisnis yang dihitung otomatis dari data buku besar dan sub-ledger perusahaan. Satu diagnosis menghasilkan skor keseluruhan `0–100`, rincian 6 dimensi, 24 indikator, ringkasan eksekutif, dan rekomendasi prioritas yang siap dibawa ke rapat direksi.

Halaman ini tersedia di menu **Laporan → Business Health Check** (`/reports/business-health-check`).

## Gambaran Umum

- **Deterministik, bukan tebakan.** Skor dihitung dari jurnal terposting, piutang/utang terbuka, persediaan, aset tetap, data kehadiran dan penggajian, serta kepatuhan pajak dan rekonsiliasi. Nilai yang sama menghasilkan skor yang sama.
- **Berbasis periode.** Setiap diagnosis mencakup satu rentang tanggal (`period_start` sampai `period_end`) dan membandingkannya dengan periode setara sebelumnya (otomatis, atau diisi manual saat pembuatan).
- **Konsolidasi atau per cabang.** Pengguna dengan akses seluruh cabang dapat membuat diagnosis konsolidasi tingkat perusahaan maupun diagnosis per cabang.
- **Riwayat tersimpan.** Setiap diagnosis disimpan sebagai snapshot imutabel ber-ULID, sehingga tren antarkuartal dapat dibandingkan kapan saja.
- **Ekspor PDF.** Setiap diagnosis dapat diunduh sebagai PDF untuk rapat direksi.

## Metodologi 6 Dimensi dan 24 Indikator

Skor keseluruhan adalah rata-rata berbobot dari enam dimensi. Bobot dasar dimensi adalah:

| Dimensi | Bobot dasar | Indikator |
|---|---:|---|
| Likuiditas | 20% | KES-01 s.d. KES-04 |
| Profitabilitas | 20% | PRO-01 s.d. PRO-05 |
| Efisiensi operasional | 15% | EFI-01 s.d. EFI-05 |
| Solvabilitas dan modal | 15% | SOL-01 s.d. SOL-04 |
| SDM dan produktivitas | 15% | SDM-01 s.d. SDM-03 |
| Kepatuhan dan tata kelola | 15% | PAT-01 s.d. PAT-03 |

Setiap indikator memiliki status: **Sangat sehat**, **Sehat**, **Perlu perhatian**, **Waspada**, **Kritis**, atau **Data tidak tersedia**. Skor indikator, nilai saat ini, dan target benchmark ditampilkan pada halaman detail.

### Likuiditas (KES)

1. **KES-01 — Rasio kas harian.** Berapa hari pengeluaran operasional dapat ditutup oleh kas yang tersedia.
2. **KES-02 — Rasio lancar.** Perbandingan aset lancar terhadap kewajiban lancar.
3. **KES-03 — Perputaran dan umur piutang.** Rata-rata hari penagihan (DSO) dan porsi piutang lewat jatuh tempo.
4. **KES-04 — Arus kas operasional bersih.** Arus kas bersih periode berjalan.

### Profitabilitas (PRO)

1. **PRO-01 — Margin laba kotor.** Laba kotor dibandingkan penjualan.
2. **PRO-02 — Margin laba bersih.** Laba bersih dibandingkan penjualan.
3. **PRO-03 — Imbal hasil aset.** Laba bersih disetahunkan dibandingkan total aset.
4. **PRO-04 — Tren laba bersih.** Pertumbuhan laba bersih dibandingkan periode sebelumnya.
5. **PRO-05 — Pencapaian anggaran dan titik impas.** Pendapatan terhadap target anggaran atau cakupan biaya tetap.

### Efisiensi Operasional (EFI)

1. **EFI-01 — Perputaran persediaan (DIO).** Rata-rata hari persediaan tersimpan sebelum terjual.
2. **EFI-02 — Rasio HPP terhadap penjualan.** Porsi harga pokok penjualan terhadap pendapatan.
3. **EFI-03 — Ketepatan pengadaan dan varians produksi.** Pesanan pembelian tepat waktu dan penyimpangan biaya produksi.
4. **EFI-04 — Risiko stok lambat bergerak dan kedaluwarsa.** Porsi nilai persediaan yang berisiko.
5. **EFI-05 — Akurasi persediaan.** Selisih opname dan penyesuaian terhadap nilai persediaan.

### Solvabilitas dan Modal (SOL)

1. **SOL-01 — Rasio utang terhadap ekuitas.** Tingkat leverage perusahaan.
2. **SOL-02 — Struktur utang jangka pendek dan umur utang usaha.** Porsi utang usaha yang lewat jatuh tempo.
3. **SOL-03 — Kesehatan aset tetap.** Nilai buku bersih terhadap nilai perolehan aset tetap.
4. **SOL-04 — Rasio penutupan kewajiban (proksi DSCR).** Laba operasional terhadap kewajiban lancar.

### SDM dan Produktivitas (SDM)

1. **SDM-01 — Rasio beban gaji terhadap omzet.** Beban tenaga kerja dibandingkan pendapatan.
2. **SDM-02 — Pendapatan per karyawan aktif.** Tren produktivitas per karyawan.
3. **SDM-03 — Disiplin kehadiran dan lembur.** Tingkat kehadiran dan porsi lembur terhadap gaji pokok.

### Kepatuhan dan Tata Kelola (PAT)

1. **PAT-01 — Kepatuhan pajak dan ketepatan pembayaran.** Dokumen pajak tertunggak dan tagihan yang dibayar tepat waktu.
2. **PAT-02 — Integritas buku besar dan penutupan periode.** Neraca saldo seimbang, jurnal draf lampau, dan penutupan bulan sebelumnya.
3. **PAT-03 — Cakupan rekonsiliasi kas dan bank.** Akun kas dan bank yang sudah terekonsiliasi.

## Profil Tolok Ukur Industri

Target setiap indikator mengikuti profil industri yang dipilih saat diagnosis dibuat:

| Profil | Kode | Fokus tolok ukur |
|---|---|---|
| Perdagangan umum | `general_trading` | Usaha dagang dan distribusi; penagihan sekitar 30 hari, margin kotor sekitar 25%, persediaan sekitar 45 hari. |
| Jasa profesional | `professional_services` | Usaha jasa dengan persediaan kecil; margin kotor sekitar 50%, beban tenaga kerja lebih tinggi, indikator persediaan dikecualikan secara adil. |
| Manufaktur | `manufacturing` | Produksi dengan bahan baku, barang dalam proses, dan barang jadi; persediaan sekitar 60 hari dan leverage lebih tinggi. |
| Ritel | `retail` | Perputaran cepat dan margin tipis; penagihan sekitar 7 hari, margin kotor sekitar 20%, persediaan sekitar 40 hari. |

Tolok ukur kepatuhan sama untuk semua profil. Profil hanya mengubah target indikator, bukan rumus skor.

## Redistribusi Bobot yang Adil (`DATA_TIDAK_TERSEDIA`)

Tidak semua indikator selalu memiliki data. Contohnya, usaha jasa tanpa persediaan tidak dapat dinilai dengan indikator persediaan, dan perusahaan yang belum mencatat penggajian belum dapat menilai indikator SDM.

- Indikator tanpa data diberi status **Data tidak tersedia** dan tidak diberi skor palsu.
- Dimensi yang tidak memiliki cukup indikator terukur **dikecualikan** dari skor keseluruhan.
- Bobot dimensi yang dikecualikan **dibagikan secara proporsional** ke dimensi yang masih terukur, sehingga total bobot efektif selalu 100%.
- Halaman detail menampilkan **bobot dasar** dan **bobot efektif** setiap dimensi, beserta jumlah indikator terukur, agar keputusan tetap transparan.
- Bila sama sekali belum ada data buku besar pada periode tersebut, sistem tidak memberi alarm palsu: skor tidak dihitung dan ringkasan menyarankan pencatatan transaksi terlebih dahulu.

## Pengayaan Narasi AI On-Premise

Secara bawaan, narasi laporan bersifat **deterministik** dan dibangun dari template terjemahan yang sama dengan angka laporan.

Saat opsi **Perkaya narasi dengan AI** diaktifkan:

- Enricher hanya menerima **vektor agregat** dari mesin deterministik: skor, status indikator, dan nilai agregat.
- **Nol PII**: nama pelanggan/pemasok, nama karyawan, nomor dokumen, dan judul bebas yang diketik pengguna tidak pernah dikirim ke model.
- Bila model LLM tidak tersedia, timeout, atau gagal, laporan otomatis jatuh ke `deterministic_fallback` tanpa error dan tanpa kehilangan skor.
- Sumber narasi ditampilkan pada kartu ringkasan: `deterministic`, `ai_enriched`, atau `deterministic_fallback`.

Asisten AI juga menyediakan tool **`business_health_summary`** untuk menjawab pertanyaan tentang diagnosis terbaru. Tool ini mematuhi cakupan cabang pengguna dan menolak permintaan konsolidasi bagi pengguna yang tidak memiliki akses seluruh cabang.

## Hak Akses Konsolidasi dan Cabang

- **Konsolidasi (`branch_id` kosong)** mencakup seluruh perusahaan dan hanya dapat dibuat, dilihat, didaftar, serta diunduh PDF-nya oleh pengguna dengan izin `view_all_branches`.
- **Pengguna terikat satu cabang** hanya dapat membuat dan membaca diagnosis untuk cabangnya sendiri. Permintaan konsolidasi atau cabang lain ditolak dengan `403`, bukan menampilkan data sebagian.
- Record milik perusahaan lain selalu menghasilkan `404` seragam, termasuk bila ULID diketahui.
- Daftar diagnosis otomatis dibatasi ke cabang yang diizinkan; filter cabang dan filter grade hanya mempersempit hasil yang sudah aman.
- Izin yang dipakai: `business_health_check.view` (lihat), `business_health_check.create` (buat), dan `business_health_check.export` (unduh PDF).

## Membuat Diagnosis

1. Buka **Laporan → Business Health Check**.
2. Klik **Buat Diagnosis Baru**.
3. Isi **judul diagnosis** yang deskriptif, misalnya `Evaluasi Kesehatan Bisnis Konsolidasi — Kuartal IV 2026`.
4. Tentukan **tanggal mulai** dan **tanggal selesai** periode. Pemilih tanggal memakai format tanggal regional yang berlaku.
5. Pilih **cakupan cabang**. Pengguna dengan akses seluruh cabang dapat memilih **Konsolidasi (seluruh perusahaan)** atau cabang tertentu. Pengguna terikat cabang hanya melihat cabangnya.
6. Pilih **profil tolok ukur industri**.
7. Opsional: aktifkan **Perkaya narasi dengan AI**.
8. Klik **Jalankan diagnosis**. Sistem menghitung skor dari data yang sudah terposting, menyimpan snapshot, lalu membuka halaman detail.

Periode harus berada di dalam tahun fiskal yang tersedia. Bila belum ada tahun fiskal yang mencakup periode tersebut, sistem menolak pembuatan dengan pesan yang jelas; buat tahun fiskal terlebih dahulu.

## Membaca Halaman Detail

Halaman detail (`/reports/business-health-check/{ulid}`) menampilkan:

- **Kartu skor utama** `0–100`, badge grade, tren dibandingkan diagnosis sebelumnya, kelengkapan data, profil industri, dan sumber narasi.
- **Ringkasan eksekutif**: narasi utama, daftar hal positif, dan daftar hal yang perlu diperhatikan.
- **Enam kartu dimensi** (`D1`–`D6`): skor dimensi, badge grade, bobot dasar vs bobot efektif, narasi dimensi, catatan profil, dan tabel indikator (kode, nilai, status, skor, target benchmark).
- **Rekomendasi prioritas**: badge prioritas `Tinggi` / `Sedang` / `Rendah`, kode indikator, nilai saat ini vs target benchmark, dan langkah tindakan (`action_detail`).

Daftar diagnosis pada halaman indeks menampilkan judul, periode, cakupan, profil, skor, badge grade, perubahan skor, dan kelengkapan data. Gunakan filter cakupan dan grade untuk mempersempit riwayat.

## Ekspor PDF untuk Rapat Direksi

Klik **Unduh PDF Direksi** pada halaman detail. PDF dibuat server-side dan mencakup:

- Sampul ringkasan eksekutif dengan identitas perusahaan dinamis (nama dan logo dari pengaturan perusahaan).
- Kartu skor keseluruhan dan enam dimensi.
- Tabel 24 indikator beserta status, nilai, dan target benchmark.
- Matriks rekomendasi prioritas.

PDF mengikuti locale yang aktif saat diunduh (`id` atau `en`). Tombol unduh memerlukan izin `business_health_check.export`.

## Pertanyaan Umum

**Mengapa skor berbeda dengan laporan laba rugi?**
BHC menilai kesehatan bisnis dari banyak dimensi, bukan hanya laba. Perbedaan kecil dapat muncul karena pembulatan, periode pembanding, atau indikator yang dikecualikan karena data tidak tersedia.

**Mengapa satu dimensi bertanda "Dikecualikan"?**
Dimensi tersebut tidak memiliki cukup indikator terukur pada periode itu. Bobotnya dipindahkan ke dimensi lain dan bobot efektif ditampilkan pada kartu dimensi.

**Apakah menghapus jurnal mengubah diagnosis lama?**
Tidak. Setiap diagnosis adalah snapshot yang tersimpan. Perubahan data hanya memengaruhi diagnosis baru.

**Apakah aman mengaktifkan AI?**
Ya, selama kebijakan on-premise dipatuhi. Enricher tidak mengirim PII dan selalu memiliki fallback deterministik. Untuk lingkungan yang melarang pemanggilan LLM sama sekali, biarkan opsi AI nonaktif.
