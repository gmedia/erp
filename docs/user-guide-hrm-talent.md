# Panduan: SDM Talenta (Rekrutmen & Performa)

## Recruitment

Modul **Rekrutmen** mengelola kebutuhan karyawan baru, dari lowongan sampai pelamar diterima dan
dikonversi menjadi karyawan. Menu berada di **HR & Payroll > Recruitment**.

Halaman yang tersedia:

- **Lowongan Kerja** (`/hr/recruitment/vacancies`): buat lowongan, atur headcount, cabang,
  departemen, dan jabatan. Status lowongan berpindah `draft` > `open` > `closed`, atau
  `cancelled` dari `draft` atau `open`. Status tertutup dan dibatalkan tidak dapat dibuka lagi.
- **Pelamar** (`/hr/recruitment/applicants`): catat pelamar pada suatu lowongan dan unggah CV
  (PDF, DOC, atau DOCX maksimal 5 MB). Pindahkan tahap pelamar: `applied` > `screening` >
  `interview` > `offer`. Tahap `rejected` dan `withdrawn` dapat dipilih dari tahap aktif mana
  pun. Tahap `hired` hanya tercapai lewat konversi.
- **Papan pipeline**: tampilan pelamar per tahap untuk satu lowongan. Pindahkan pelamar dengan
  tombol aksi pada kartu, tanpa drag and drop.
- **Konversi menjadi Karyawan**: pada detail pelamar yang belum ditolak atau mengundurkan diri,
  konversi membuat data karyawan dari data pelamar. Aksi ini hanya berlaku sekali. Setelah
  berhasil, tautan ke karyawan hasil konversi ditampilkan.
- **Penawaran Kerja** (`/hr/recruitment/offers`): catat penawaran gaji kepada pelamar.

Tahap pelamar yang sudah terminal (`hired`, `rejected`, `withdrawn`) tidak dapat diubah lagi.
Tombol aksi hanya tampil bila akun Anda memiliki izin `recruitment.*` yang sesuai. Izin tetap
diperiksa ulang oleh server saat aksi dijalankan.

---

## Performance

Modul penilaian kinerja mengelola siklus penilaian, indikator KPI, dan penilaian per karyawan.
Panduan lengkap akan diperluas pada PR berikutnya (PR8).

Halaman terkait:

- **Siklus Penilaian** (`/hrm/appraisal-cycles`): buat siklus periode, aktifkan setelah total bobot KPI aktif tepat 100, lalu tutup siklus.
- **Indikator KPI** (`/hrm/kpi-indicators`): kelola kode, bobot, skor maksimum, dan status aktif indikator.
- **Penilaian Karyawan** (`/hrm/employee-appraisals`): buat penilaian per karyawan, isi skor per indikator, lalu kirim, kalibrasi, dan finalisasi.

Catatan: karyawan tidak dapat mengkalibrasi penilaiannya sendiri (pemisahan tugas).
