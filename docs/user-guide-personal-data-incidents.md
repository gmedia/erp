# Panduan: Insiden Data Pribadi

## Gambaran Umum

Halaman **Insiden Data Pribadi** (`/personal-data-incidents`) adalah register internal untuk mencatat dugaan maupun
kejadian kegagalan pelindungan data pribadi (kebocoran data), memantau tenggat pemberitahuan 72 jam, mendokumentasikan
tindakan mitigasi, menjalankan persetujuan penutupan dua orang, dan mengunduh berita acara PDF berkop perusahaan.

> **Pernyataan penting:** Fitur dan panduan ini hanya merupakan **alat pencatatan internal**, **bukan nasihat hukum** dan
> **bukan jaminan kepatuhan terhadap peraturan perundang-undangan**. Seluruh prosedur respons insiden, kewajiban pelaporan,
> serta kesesuaian dengan naskah resmi peraturan pelaksana seperti **PP 33/2026** wajib diperiksa dan diverifikasi oleh
> tim hukum perusahaan terhadap naskah resmi di JDIH sebelum dijadikan dasar keputusan.

## Larangan menyimpan data pribadi mentah

Register ini hanya menyimpan metadata insiden (judul umum, tingkat keparahan, kategori data terdampak, perkiraan jumlah
subjek, kronologi ringkas, tindakan mitigasi, dan nomor referensi pemberitahuan).

**Jangan pernah memasukkan** ke dalam judul, ringkasan, tindakan mitigasi, catatan penutupan, maupun nomor referensi:

- nomor KTP/NIK, NPWP, atau nomor rekening;
- alamat email pribadi atau nomor telepon subjek terdampak;
- salinan/dump data yang bocor.

## Izin akses

| Izin | Kegunaan |
|---|---|
| `personal_data_incident` | Melihat daftar, rincian, dan mengunduh berita acara PDF |
| `personal_data_incident.create` | Mencatat, mengubah insiden terbuka, menghapus insiden `detected`, memulai penilaian, mencatat pemberitahuan, dan mengajukan penutupan |
| `personal_data_incident.approve_close` | Menyetujui penutupan dua orang untuk insiden yang sudah diajukan penutupannya |

Izin baru dibuat oleh migrasi dan **tidak diberikan otomatis** ke pengguna atau paket izin mana pun. Admin memberikannya
melalui halaman **Izin Akses**. Bila menu belum tampil di sidebar, jalankan
`php artisan db:seed --class=MenuSeeder --force` lalu muat ulang browser.

Pengguna yang dibatasi satu cabang hanya dapat melihat dan mengelola insiden pada cabangnya sendiri.

## Langkah-langkah

1. Klik **Tambah**, isi judul singkat non-sensitif, tingkat keparahan (`low`, `medium`, `high`, `critical`), waktu
   deteksi, kategori data terdampak, perkiraan jumlah subjek, ringkasan, dan tindakan mitigasi awal bila ada.
2. Setelah insiden dicatat (status **Terdeteksi**), tenggat 72 jam dihitung otomatis dari waktu deteksi mengikuti
   pengaturan `personal_data_deadline_hours` (bawaan **72 jam kalender**, termasuk akhir pekan).
3. Klik **Mulai penilaian** untuk memindahkan status ke **Dinilai** dan memperbarui catatan mitigasi.
4. Setelah otoritas dan/atau subjek terdampak diberi tahu, klik **Catat pemberitahuan**, isi minimal salah satu waktu
   pemberitahuan (`Otoritas` atau `Subjek`) beserta nomor referensi surat/tiket bila tersedia. Status berpindah ke
   **Dilaporkan**.
5. Setelah penanganan selesai, klik **Ajukan penutupan** dan tulis catatan penutupan. Status tetap **Dilaporkan** dengan
   penanda **Menunggu persetujuan tutup**.
6. Pengguna **lain** yang memiliki izin `personal_data_incident.approve_close` membuka rincian insiden dan mengklik
   **Setujui penutupan**. Pengaju penutupan tidak dapat menyetujui penutupannya sendiri.
7. Unduh **Berita acara (PDF)** kapan saja untuk arsip investigasi internal maupun lampiran rapat peninjauan.

## Tenggat 72 jam

- **Sesuai jadwal (`on_track`)**: sisa waktu lebih dari 24 jam.
- **Mendekati (`approaching`)**: sisa waktu 24 jam atau kurang.
- **Melewati tenggat (`overdue`)**: waktu sekarang melewati `deadline_at` sebelum insiden ditutup.

Daftar mengurutkan insiden terbuka dengan tenggat paling dekat di urutan teratas. Setelah insiden berstatus **Ditutup**,
tanda tenggat tidak lagi aktif.

## Batas log keamanan portal (`security_logs`)

Register insiden ini **tidak menghapus atau membersihkan** tabel `security_logs`, baik untuk akun internal maupun log
keamanan yang terkait portal pelanggan/pemasok. Pemeliharaan retensi `security_logs` tetap mengikuti aturan terpisah di
[Panduan: Log Keamanan](./user-guide-security-logs.md#retensi-dan-pembersihan).

Untuk permintaan hak akses, perbaikan, atau penghapusan dari subjek data, gunakan
[Panduan: Permintaan Data Pribadi](./user-guide-personal-data-requests.md).

## Yang perlu diperiksa tim hukum

- **Ketentuan PP 33/2026 & UU 27/2022:** Verifikasi ambang waktu pelaporan, format pemberitahuan tertulis kepada otoritas
  dan subjek data, serta kewajiban dokumentasi internal terhadap naskah resmi yang berlaku di JDIH.
- **Isi berita acara PDF:** Pastikan rincian dan referensi yang dicantumkan memenuhi kebutuhan dokumentasi internal tanpa
  menyalin data pribadi mentah.
- **Retensi arsip insiden dan `security_logs`:** Tetapkan masa simpan yang sesuai untuk bukti penanganan insiden dan log
  keamanan tanpa menghapus log keamanan secara otomatis.
