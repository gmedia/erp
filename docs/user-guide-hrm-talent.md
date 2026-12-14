# Panduan SDM Talent & Absensi Biometrik

> Panduan ini mencakup modul HRM talent (Track 6D). Status fitur per bagian mengikuti
> [roadmap §4.4](./roadmap/v1.9-v2.0-roadmap.md). Panduan lengkap (tangkapan layar dan skenario) menyusul pada PR8 (#1398).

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

Mengelola siklus penilaian kinerja, indikator KPI, dan penilaian pegawai.

- Buat siklus penilaian dengan periode dan indikator KPI beserta bobotnya.
- Nilai setiap pegawai per indikator; skor dihitung dari bobot indikator.
- Atasan melakukan kalibrasi sebelum penilaian difinalisasi.
- Akses data kinerja dibatasi sesuai peran (pemisahan tugas dan UU PDP).
- Status: backend dan antarmuka penilaian sudah tersedia (PR4, #1407).

Halaman terkait:

- **Siklus Penilaian** (`/hrm/appraisal-cycles`): buat siklus periode, aktifkan setelah total bobot KPI aktif tepat 100, lalu tutup siklus.
- **Indikator KPI** (`/hrm/kpi-indicators`): kelola kode, bobot, skor maksimum, dan status aktif indikator.
- **Penilaian Karyawan** (`/hrm/employee-appraisals`): buat penilaian per karyawan, isi skor per indikator, lalu kirim, kalibrasi, dan finalisasi.

Catatan: karyawan tidak dapat mengkalibrasi penilaiannya sendiri (pemisahan tugas).

## Shift Scheduling

Mengelola pola rotasi shift, pertukaran shift antar pegawai, dan lembur otomatis di atas jadwal kerja (`WorkShift`)
dan absensi yang sudah ada.

- Pola rotasi menentukan shift per pegawai untuk periode tertentu.
- Pertukaran shift diajukan pegawai dan disetujui atasan sebelum jadwal berubah.
- Lembur dihitung dari absensi di luar jadwal dan diajukan melalui alur lembur yang sudah ada.
- Status: backend (PR5, #1402) dan antarmuka sudah tersedia (PR6, #1404).

Halaman terkait:

- **Pola Shift** (`/hrm/shift-patterns`): siklus berulang; tiap hari siklus berstatus kerja (dengan shift kerja) atau libur. Setiap hari dalam siklus wajib didefinisikan tepat sekali.
- **Rotasi Shift** (`/hrm/shift-rotations`): tetapkan pola ke karyawan pada tanggal mulai dan jumlah siklus, lalu lihat pratinjau jadwal per karyawan.
- **Pengajuan Tukar Shift** (`/hrm/shift-swaps`): setujui atau tolak pengajuan yang menunggu. Pemohon tidak dapat menyetujui pengajuannya sendiri (pemisahan tugas).
- **Aturan Lembur** (`/hrm/overtime-rules`): pengali lembur hari kerja, akhir pekan, dan hari libur per shift, beserta menit minimum agar lembur dihitung.

Akses halaman mengikuti izin `shift_schedule` dan turunannya (`shift_schedule.pattern.*`, `shift_schedule.rotation.*`, `shift_schedule.swap.*`).

## Biometric Attendance

Menerima log kehadiran dari mesin absensi sidik jari atau wajah (konektor push, PR7 #1403).

- Mesin mengirim ID pegawai dan cap waktu. ERP **tidak menyimpan data biometrik** (template sidik jari atau wajah
  tetap di perangkat).
- Setiap log diproses secara idempoten dan dicatat ke data absensi (`AttendanceRecord`); log ganda tidak
  membuat entri kedua.
- Payload dibatasi pada kunci yang diizinkan dan ukuran maksimum (#1406). Payload di luar whitelist ditolak.
- Status: backend sudah tersedia. Antarmuka perangkat dan panduan lengkap menyusul (PR8, #1398).
