# Panduan: Jadwal Pemeliharaan Aset

## Gambaran Umum

Modul Jadwal Pemeliharaan Aset mengatur rencana perawatan preventif berulang untuk setiap aset perusahaan. Sistem secara otomatis membuat catatan di [Pemeliharaan Aset](./user-guide-asset-maintenances.md) setiap hari saat jadwal aktif mencapai tanggal jatuh tempo, lalu memajukan tanggal jatuh tempo berikutnya sesuai frekuensi tanpa membuat duplikasi.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Jadwal Pemeliharaan | `/asset-maintenance-schedules` | Daftar, tambah, ubah, hapus, dan pemicu manual jadwal preventif |
| Pemeliharaan Aset | `/asset-maintenances` | Catatan pemeliharaan yang dihasilkan secara otomatis atau manual |
| Aset | `/assets` | Data dan profil aset |

## 1. Membuat Jadwal Pemeliharaan

1. Buka menu **Aset → Jadwal Pemeliharaan** (`/asset-maintenance-schedules`).
2. Klik **Tambah** untuk membuka formulir jadwal.
3. Pilih **Aset**, isi **Judul jadwal**, **Jenis pemeliharaan**, dan **Frekuensi**:
   - **Mingguan** (setiap 7 hari)
   - **Bulanan** (setiap 1 bulan tanpa melewati akhir bulan)
   - **Triwulanan** (setiap 3 bulan)
   - **Semesteran** (setiap 6 bulan)
   - **Tahunan** (setiap 1 tahun)
   - **Kustom (hari)** — wajib mengisi **Interval (hari)**
4. Tentukan **Tanggal jatuh tempo berikutnya**, serta opsional **Estimasi biaya**, **Karyawan penanggung jawab**, dan **Catatan**.
5. Pastikan **Jadwal aktif** menyala lalu klik **Simpan jadwal**.

## 2. Pembuatan Otomatis & Manual

- Penjadwal harian menjalankan perintah `asset-maintenance:generate-scheduled` setiap hari pukul 06:00.
- Untuk membuat catatan lebih cepat pada jadwal aktif yang sudah jatuh tempo, buka rincian jadwal atau menu aksi baris lalu pilih **Buat sekarang**.
- Jika jadwal memiliki penanggung jawab dengan akun pengguna, sistem mengirim notifikasi internal setelah catatan berhasil dibuat.
- Menjalankan proses lebih dari satu kali pada hari yang sama tidak akan membuat catatan pemeliharaan ganda.

## 3. Menonaktifkan atau Menghapus Jadwal

- Untuk menghentikan sementara tanpa menghapus riwayat konfigurasi, ubah jadwal lalu matikan **Jadwal aktif**.
- Menghapus jadwal hanya menghapus aturan pengulangan; catatan pemeliharaan yang sudah pernah dibuat tetap tersimpan di **Pemeliharaan Aset**.

## FAQ

**Q: Bagaimana jika tanggal jatuh tempo bulanan jatuh pada tanggal 31?**
A: Sistem memakai perhitungan tanpa luapan bulan, sehingga 31 Januari maju ke 28 Februari (atau 29 Februari pada tahun kabisat), bukan 3 Maret.

**Q: Apakah jadwal yang belum jatuh tempo bisa dibuat manual?**
A: Tidak. Pembuatan manual mengikuti aturan jatuh tempo yang sama dengan penjadwal harian agar tanggal berikutnya tidak meloncat terlalu jauh.
