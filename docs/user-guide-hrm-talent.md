# Panduan: SDM Talent & Absensi Biometrik

> Panduan ini mencakup modul HRM talent (Track 6D): rekrutmen, penilaian kinerja, shift & lembur, dan
> konektor absensi biometrik. Data demo untuk mencoba alur utama tersedia lewat seeder
> `DemoAdvancedHrmSeeder` (lihat bagian **Data Demo**).

## Gambaran Umum

| Modul | Menu | Status antarmuka |
|---|---|---|
| Rekrutmen | HR & Payroll > Recruitment | Tersedia: lowongan, pelamar, penawaran |
| Penilaian Kinerja | HRM > Performance | Tersedia: siklus, KPI, penilaian |
| Shift & Lembur | HRM > Shift Scheduling | Tersedia: pola, rotasi, tukar shift, aturan lembur |
| Absensi Biometrik | HRM > Biometric | Backend dan endpoint ingest tersedia; antarmuka manajemen perangkat belum tersedia |

Akses halaman mengikuti izin pengguna. Server selalu memeriksa ulang izin saat aksi dijalankan, jadi
tombol yang tidak tampil tidak berarti data tidak dapat diakses lewat API.

Perusahaan aktif menentukan data yang terlihat. Data milik perusahaan lain tidak pernah muncul di daftar.
Membuka data perusahaan lain lewat URL langsung menghasilkan **404** (recruitment, shift, dan biometrik)
atau **403** `company.scope_forbidden` (penilaian kinerja).

---

## Recruitment

Mengelola kebutuhan karyawan baru, dari lowongan sampai pelamar diterima dan dikonversi menjadi karyawan.

### Halaman

- **Lowongan Kerja** (`/hr/recruitment/vacancies`): buat lowongan dengan kode, judul, tipe kerja,
  kebutuhan orang (headcount), cabang, departemen, dan jabatan.
- **Pelamar** (`/hr/recruitment/applicants`): catat pelamar pada suatu lowongan, unggah CV (PDF, DOC, atau
  DOCX, maksimal 5 MB), lalu pindahkan tahap.
- **Papan pipeline**: tampilan pelamar per tahap untuk satu lowongan. Pindahkan pelamar lewat tombol aksi
  pada kartu. Drag and drop tidak tersedia.
- **Penawaran Kerja** (`/hr/recruitment/offers`): catat penawaran gaji kepada pelamar.

### Alur status lowongan

```
draft ──> open ──> closed
  └──────> cancelled   (dari draft atau open)
```

Lowongan `closed` dan `cancelled` tidak dapat dibuka kembali. Lowongan yang masih memiliki pelamar tidak
dapat dihapus (422).

### Alur tahap pelamar

```
applied > screening > interview > offer > hired
   \__________ rejected / withdrawn (dari tahap aktif mana pun) __________/
```

- Tahap `hired` hanya tercapai lewat **konversi**, bukan lewat pindah tahap biasa.
- Tahap `hired`, `rejected`, dan `withdrawn` bersifat terminal dan tidak dapat diubah lagi.
- **Konversi menjadi karyawan** hanya tersedia untuk pelamar yang belum ditolak atau mengundurkan diri.
  Konversi hanya berlaku sekali; setelah berhasil, tautan ke karyawan hasil konversi ditampilkan.

### Penawaran kerja

Penawaran memiliki status `draft`, `sent`, `accepted`, `declined`, dan `expired`. Penawaran diterbitkan
untuk satu pelamar, dan posisinya diturunkan dari lowongan asal.

---

## Performance

Mengelola siklus penilaian kinerja, indikator KPI berbobot, dan penilaian per karyawan.

### Halaman

- **Siklus Penilaian** (`/hrm/appraisal-cycles`): buat siklus dengan periode, lalu **aktifkan**. Aktivasi
  hanya dapat dilakukan jika total bobot KPI aktif tepat **100**. Tutup siklus setelah periode selesai.
- **Indikator KPI** (`/hrm/kpi-indicators`): kelola kode, nama, bobot, skor maksimum, dan status aktif.
- **Penilaian Karyawan** (`/hrm/employee-appraisals`): buat penilaian per karyawan dalam satu siklus, isi
  skor per indikator, lalu kirim, kalibrasi, dan finalisasi.

### Rumus skor

Untuk setiap indikator: `skor tertimbang = (skor / skor maksimum) × bobot`. Total penilaian adalah jumlah
seluruh skor tertimbang, dibulatkan dua desimal. Jika setiap skor sama dengan skor maksimum dan bobot
berjumlah 100, totalnya 100.

### Alur status penilaian

```
draft ──> submitted ──> calibrated ──> finalized
```

- **Kirim**: penilaian yang sudah dikirim tidak dapat diubah skornya.
- **Kalibrasi**: dilakukan oleh atasan (reviewer) atau HR.
- **Finalisasi**: penilaian final dan tidak dapat diubah lagi.

Karyawan **tidak dapat mengkalibrasi penilaiannya sendiri** (pemisahan tugas, SoD). Penilaian yang bukan
milik pengguna (bukan karyawan yang dinilai, reviewer, atau HR) tidak tampil dan tidak dapat dibuka.

---

## Shift Scheduling

Mengelola pola rotasi shift, pertukaran shift antar pegawai, dan aturan lembur di atas jadwal kerja
(`WorkShift`) dan absensi yang sudah ada.

### Halaman

- **Pola Shift** (`/hrm/shift-patterns`): siklus berulang. Setiap hari dalam siklus wajib didefinisikan
  **tepat sekali**; setiap hari harus berstatus kerja (dengan shift) atau libur, tidak keduanya.
- **Rotasi Shift** (`/hrm/shift-rotations`): tetapkan pola ke karyawan mulai tanggal tertentu, lalu lihat
  pratinjau jadwal per karyawan.
- **Pengajuan Tukar Shift** (`/hrm/shift-swaps`): setujui atau tolak pengajuan yang menunggu.
- **Aturan Lembur** (`/hrm/overtime-rules`): pengali lembur hari kerja, akhir pekan, dan hari libur per
  shift, beserta menit minimum agar lembur dihitung.

### Tukar shift

```
pending ──> approved
   ├──────> rejected
   └──────> cancelled   (oleh pemohon)
```

- Pemohon **tidak dapat menyetujui pengajuannya sendiri** (pemisahan tugas).
- Hanya satu pengajuan `pending` per pemohon untuk tanggal yang sama. Setelah ditolak atau dibatalkan,
  pemohon boleh mengajukan ulang.

### Lembur

Lembur dihitung dari absensi di luar jadwal dan diajukan melalui alur lembur yang sudah ada. Pengali
lembur mengikuti jenis hari (kerja, akhir pekan, libur) dari aturan lembur shift yang berlaku.

Akses halaman mengikuti izin `shift_schedule` dan turunannya (`shift_schedule.pattern.*`,
`shift_schedule.rotation.*`, `shift_schedule.swap.*`).

---

## Biometric Attendance

Menerima log kehadiran dari mesin absensi sidik jari atau wajah lewat **konektor push**. Mesin mengirim
data ke ERP; ERP tidak menarik data dari mesin.

> **Catatan:** antarmuka manajemen perangkat dan halaman log belum tersedia di menu. Pendaftaran perangkat
> dan pemantauan log saat ini dilakukan lewat API (`/api/biometric-devices`, `/api/biometric-attendance-logs`)
> oleh administrator. Panduan ini menjelaskan konektor, yang berlaku terlepas dari antarmuka.

### Prinsip keamanan data

- ERP **tidak menyimpan template biometrik** (template sidik jari atau wajah). Template tetap berada di
  perangkat. Payload yang memuat kunci `template`, `fingerprint`, `face`, atau sejenisnya ditolak (422).
- ERP hanya menyimpan **kode karyawan, cap waktu, dan arah** (masuk/keluar) dari setiap punch.
- Token perangkat disimpan sebagai **hash SHA-256**. Token plaintext hanya ditampilkan sekali saat perangkat
  dibuat dan tidak dapat dibaca lagi.

### Mendaftarkan perangkat (API administrator)

`POST /api/biometric-devices` dengan izin `biometric_device.create`:

```json
{ "name": "Mesin Lobi Utama", "serial_number": "ZK-LOBBY-01", "branch_id": 1 }
```

- `serial_number`: huruf, angka, titik, garis bawah, atau strip; unik per perusahaan.
- Simpan **token** yang dikembalikan pada respons pembuatan. Token tidak akan ditampilkan lagi.
- Jika token hilang, nonaktifkan perangkat (`is_active: false`) lalu buat perangkat baru.

### Mengonfigurasi mesin

Atur mesin agar mengirim setiap punch ke endpoint berikut dengan header `Authorization: Bearer <token>`:

```
POST /api/biometric/attendance
Content-Type: application/json
Authorization: Bearer <token-perangkat>

{
  "employee_code": "EMP-000003",
  "punched_at": "2027-03-12T07:55:00+07:00",
  "direction": "in"
}
```

- `employee_code`: kode karyawan di ERP (wajib).
- `punched_at`: cap waktu ISO 8601 dengan zona waktu (wajib).
- `direction`: `in` atau `out`. Nilai lain dicatat sebagai `unknown`.
- `device_serial` (opsional): nomor seri perangkat. Hanya kunci dalam whitelist yang disimpan.

Respons:

| Kondisi | Respons |
|---|---|
| Punch baru diterima | 201 |
| Punch duplikat (perangkat, karyawan, waktu, dan arah sama) | 200, tanpa entri absensi baru |
| Token salah atau perangkat nonaktif | 401 (tidak membedakan penyebab) |
| Kode karyawan tidak dikenal atau tanpa cabang | 422 (log tetap tersimpan) |
| Payload melebihi batas ukuran | 422 |

Setiap log diproses **idempoten**: punch yang sama tidak membuat entri absensi kedua. Log yang berhasil
diproses menautkan ke baris absensi harian.

### Izin

- `biometric_device` (dan `.create`, `.edit`, `.delete`): kelola perangkat.
- `biometric_log`: lihat log absensi biometrik.

Endpoint ingest tidak memakai akun pengguna. Ia diautentikasi hanya oleh token perangkat dan dibatasi laju
permintaannya.

---

## Data Demo

Seeder `DemoAdvancedHrmSeeder` mengisi data realistis agar alur utama dapat dicoba. Seeder bersifat
idempoten: menjalankannya ulang tidak menambah baris, dan tidak menghapus data.

| Data | Jumlah | Isi |
|---|---|---|
| Lowongan | 4 | 2 `open`, 2 `draft`, dengan tipe kerja berbeda |
| Pelamar | 10 | Tersebar di tahap `applied`, `screening`, `interview`, `offer`, `hired`, `rejected`, `withdrawn` |
| Penawaran | 3 | `draft`, `sent`, dan `accepted` |
| Siklus penilaian | 2 | 1 `closed` (Semester I 2027), 1 `active` (Semester II 2027) |
| Indikator KPI | 7 | Bobot 20+20+15+15+10+10+10 = 100 |
| Penilaian karyawan | 8 | `draft`, `submitted`, `calibrated`, `finalized` |
| Pola shift | 3 | Siklus 4, 6, dan 2 hari |
| Rotasi shift | 6 | Karyawan pada beberapa pola |
| Pengajuan tukar shift | 2 | 1 `pending`, 1 `approved` |
| Aturan lembur | 2 | Untuk shift pagi dan malam |
| Perangkat biometrik | 2 | Lobi utama dan gerbang gudang |
| Log punch biometrik | 12 | Tanpa template; tertaut ke absensi bila hari itu sudah ada |

Nama karyawan dan pelamar memakai domain `example.com`. Tanggal mengikuti periode demo.

### Token perangkat demo

Token perangkat demo bersifat **publik** dan hanya untuk uji lokal. Token dibentuk dari nomor seri
perangkat, dan hanya hash-nya yang disimpan. Bagian biometrik **tidak dibuat saat `APP_ENV=production`**.
Jangan pernah memakai token demo pada perangkat sungguhan.

### Cara memeriksa data demo

Setelah menjalankan seeder, daftar berikut harus menampilkan data:

- Lowongan Kerja: ada lowongan `open` dan `draft`.
- Siklus Penilaian: ada siklus `active` dan `closed`.
- Pola Shift dan Pengajuan Tukar Shift: ada pola dan minimal satu pengajuan `pending`.
- Total bobot KPI tujuh indikator demo berjumlah 100.
