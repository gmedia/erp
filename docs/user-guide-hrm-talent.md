# Panduan: SDM & Talenta (HRM Talent)

## Gambaran Umum

Panduan ini memuat modul SDM dan talenta. Bagian penjadwalan shift menjelaskan pola rotasi,
penugasan karyawan, pengajuan tukar shift, dan aturan lembur.

Contoh di panduan ini memakai data netral (perusahaan **perusahaan.contoh**). Nama perusahaan
diambil dari pengaturan perusahaan Anda.

## Shift Scheduling

Penjadwalan shift kompleks memakai empat halaman:

- **Pola Shift** (`/hrm/shift-patterns`): siklus berulang, tiap hari siklus berstatus kerja
  (dengan shift kerja) atau libur. Setiap hari dalam siklus wajib didefinisikan tepat sekali.
- **Rotasi Shift** (`/hrm/shift-rotations`): tetapkan pola ke karyawan pada tanggal mulai dan
  jumlah siklus, lalu lihat pratinjau jadwal per karyawan.
- **Pengajuan Tukar Shift** (`/hrm/shift-swaps`): setujui atau tolak pengajuan yang menunggu.
  Pemohon tidak dapat menyetujui pengajuannya sendiri (pemisahan tugas).
- **Aturan Lembur** (`/hrm/overtime-rules`): pengali lembur hari kerja, akhir pekan, dan hari
  libur per shift, beserta menit minimum agar lembur dihitung.

Akses halaman mengikuti izin `shift_schedule` dan turunannya (`shift_schedule.pattern.*`,
`shift_schedule.rotation.*`, `shift_schedule.swap.*`).
