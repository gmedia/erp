# Panduan: Persetujuan Saya

## Gambaran Umum

**Persetujuan Saya** adalah halaman kotak masuk persetujuan untuk pengguna yang memiliki peran penyetuju. Halaman ini menampilkan semua permintaan persetujuan yang ditujukan kepada Anda, baik yang menunggu persetujuan (Menunggu), sudah disetujui (Disetujui), sudah ditolak (Ditolak), maupun semua permintaan yang pernah diproses (Semua Permintaan). Dari halaman ini, Anda bisa menyetujui atau menolak dokumen secara langsung tanpa harus membuka halaman rincian dokumen terkait.

Fitur ini terintegrasi dengan sistem **Alur Persetujuan** yang mengatur alur persetujuan berjenjang (multi-level approval). Setiap permintaan menampilkan informasi lengkap: jenis dokumen, ID dokumen, pemohon, tanggal permintaan, status, dan tombol aksi setujui/tolak.

---

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Persetujuan Saya | `/my-approvals` | Kotak masuk persetujuan untuk pengguna yang sudah masuk |
| Alur Persetujuan | `/approval-flows` | Konfigurasi alur persetujuan (admin) |
| Delegasi Persetujuan | `/approval-delegations` | Delegasi persetujuan ke pengguna lain |
| Pemantauan Persetujuan | `/approval-monitoring` | Dasbor pemantauan persetujuan (manajer) |
| Jejak Audit Persetujuan | `/approval-audit-trail` | Log riwayat semua aktivitas persetujuan |

---

## 1. Mengakses Persetujuan Saya

### Langkah-langkah

1. Masuk ke sistem ERP dengan akun yang memiliki peran penyetuju.
2. Buka menu **Persetujuan Saya** melalui bilah samping atau navigasi utama.
3. Halaman akan menampilkan kotak masuk dengan 4 tab:
   - **Menunggu** — Permintaan yang menunggu persetujuan Anda.
   - **Disetujui** — Permintaan yang sudah Anda setujui.
   - **Ditolak** — Permintaan yang sudah Anda tolak.
   - **Semua Permintaan** — Semua permintaan yang pernah ditujukan kepada Anda.

### Prasyarat

| Prasyarat | Penjelasan |
|-----------|------------|
| Izin Akses | Pengguna harus memiliki izin akses yang sesuai dengan langkah Alur Persetujuan (misal: `approve_purchase_order`, `approve_supplier_bill`) |
| Penugasan Peran | Pengguna harus terdaftar sebagai penyetuju di salah satu langkah pada Alur Persetujuan |
| Alur Persetujuan Aktif | Alur Persetujuan untuk dokumen tersebut harus berstatus `Active` |

---

## 2. Memahami Informasi Permintaan

Setiap baris permintaan menampilkan kolom informasi berikut:

| Kolom | Penjelasan | Contoh |
|-------|------------|---------|
| **Document Type** | Jenis dokumen yang meminta persetujuan | `Purchase Order`, `Supplier Bill`, `Asset Disposal` |
| **Document ID** | ID unik dokumen (klik untuk menuju rincian) | `PO-2026-000001` |
| **Requester** | Nama pengguna yang mengirim permintaan | `John Doe` |
| **Request Date** | Tanggal permintaan dibuat | `2026-01-15 09:30` |
| **Status** | Status persetujuan saat ini | `Pending`, `Approved`, `Rejected` |
| **Current Step** | Langkah persetujuan yang sedang aktif | `Level 2 - Manager` |
| **Actions** | Tombol setujui/tolak (hanya di tab Menunggu) | `Approve`, `Reject` |

---

## 3. Menyetujui Permintaan

### Langkah-langkah

1. Buka tab **Menunggu** di halaman Persetujuan Saya.
2. Identifikasi permintaan yang ingin Anda setujui.
3. Klik tombol **Setujui** pada baris permintaan tersebut.

4. Jika alur persetujuan mengharuskan komentar:
   - Dialog konfirmasi akan muncul.
   - Isi kolom **Komentar** dengan alasan atau catatan persetujuan.
   - Klik **Kirim** untuk menyelesaikan persetujuan.

5. Jika tidak ada komentar wajib:
   - Persetujuan langsung diproses.
   - Status berubah menjadi `Approved` (di langkah Anda).
   - Permintaan berpindah ke langkah berikutnya jika masih ada level persetujuan di atasnya, atau dokumen berstatus disetujui penuh jika Anda adalah penyetuju terakhir.

### Validasi Otomatis

| Validasi | Penjelasan |
|----------|------------|
| Pemeriksaan Izin Akses | Sistem memverifikasi Anda memiliki izin akses untuk menyetujui dokumen tersebut |
| Urutan Langkah | Persetujuan harus berurutan sesuai langkah di Alur Persetujuan |
| Pemeriksaan Delegasi | Jika ada delegasi aktif, permintaan bisa ditujukan ke penerima delegasi |

---

## 4. Menolak Permintaan

### Langkah-langkah

1. Buka tab **Menunggu** di halaman Persetujuan Saya.
2. Identifikasi permintaan yang ingin Anda tolak.
3. Klik tombol **Tolak** pada baris permintaan tersebut.

4. Dialog penolakan akan muncul (komentar **wajib** diisi):
   - Isi kolom **Alasan** dengan alasan penolakan.
   - Klik **Kirim Penolakan**.

5. Status permintaan berubah menjadi `Rejected`.
6. Pemohon akan menerima notifikasi bahwa dokumen ditolak.
7. Dokumen kembali ke pemohon untuk revisi atau pembatalan.

### Catatan Penting

| Catatan | Penjelasan |
|---------|------------|
| Komentar Wajib | Penolakan selalu mengharuskan komentar untuk jejak audit |
| Notifikasi | Pemohon mendapat notifikasi penolakan dengan alasan yang Anda tulis |
| Tidak Bisa Dibatalkan | Penolakan bersifat final — pemohon harus mengirim ulang dokumen jika ingin persetujuan baru |

---

## 5. Melihat Rincian Dokumen

Sebelum menyetujui atau menolak, Anda bisa membuka rincian dokumen untuk memverifikasi informasi.

### Langkah-langkah

1. Klik **Document ID** pada baris permintaan (misal: `PO-2026-000001`).
2. Sistem akan menuju halaman rincian dokumen tersebut.
3. Periksa informasi dokumen: nominal, item, pemohon, lampiran, dll.
4. Kembali ke Persetujuan Saya untuk melakukan aksi setujui/tolak.

---

## 6. Memahami Siklus Alur Persetujuan

Permintaan persetujuan mengikuti siklus yang ditentukan oleh Alur Persetujuan. Diagram berikut menunjukkan alur umum:

```
Permintaan Dibuat → Menunggu → (Setujui/Tolak) → Status Final
     ↓                              ↓
  Langkah 1 Menunggu          Langkah 1 Disetujui
     ↓                              ↓
  Langkah 2 Menunggu          Langkah 2 Disetujui
     ↓                              ↓
  Langkah N Menunggu          Disetujui Penuh
     ↓                              ↓
  (Ditolak)                   Dokumen Diproses
     ↓
  Dikembalikan ke Pemohon
```

### Status Persetujuan

| Status | Penjelasan |
|--------|------------|
| **Menunggu** | Menunggu persetujuan di langkah tertentu |
| **Disetujui (Sebagian)** | Sudah disetujui di beberapa langkah, masih ada langkah berikutnya |
| **Disetujui (Final)** | Semua langkah disetujui, dokumen disetujui penuh |
| **Ditolak** | Ditolak di salah satu langkah, alur kerja berhenti |
| **Dibatalkan** | Pemohon membatalkan permintaan sebelum persetujuan selesai |

### Persetujuan Berjenjang

Jika Alur Persetujuan memiliki lebih dari satu langkah:

```
Langkah 1 (Penyelia) → Langkah 2 (Manajer) → Langkah 3 (Direktur) → Final
```

- Setelah Anda menyetujui di Langkah 1, permintaan otomatis berpindah ke Langkah 2.
- Penyetuju Langkah 2 akan menerima permintaan di kotak masuk mereka.
- Proses berlanjut hingga langkah terakhir atau ada penolakan.

---

## 7. Delegasi Persetujuan

Jika Anda tidak bisa memproses persetujuan (cuti, sakit, perjalanan), Anda bisa mendelegasikan persetujuan ke pengguna lain.

### Penyiapan Delegasi

1. Buka menu **Delegasi Persetujuan** (`/approval-delegations`).
2. Klik **Tambah**.
3. Isi formulir:
   - **Pemberi Delegasi** — Pengguna Anda (terpilih otomatis).
   - **Penerima Delegasi** — Pengguna yang akan menerima delegasi.
   - **Jenis Dokumen** — Jenis dokumen yang didelegasikan (atau Semua).
   - **Tanggal Mulai** — Tanggal mulai delegasi.
   - **Tanggal Berakhir** — Tanggal berakhir delegasi.
   - **Alasan** — Alasan delegasi (wajib).
4. Klik **Simpan**.

### Dampak Delegasi

| Dampak | Penjelasan |
|--------|------------|
| Perutean Permintaan | Permintaan persetujuan akan dirutekan ke penerima delegasi selama periode aktif |
| Jejak Audit | Semua persetujuan oleh penerima delegasi tercatat sebagai persetujuan yang didelegasikan |
| Notifikasi | Penerima delegasi tidak otomatis mendapat notifikasi; pantau tab Menunggu Persetujuan Saya |

---

## 8. Tips & Praktik Terbaik

| Tips | Penjelasan |
|------|------------|
| **Periksa Rincian Sebelum Menyetujui** | Selalu klik Document ID untuk verifikasi informasi dokumen |
| **Komentar yang Jelas** | Tulis komentar spesifik saat menyetujui/menolak untuk jejak audit yang baik |
| **Waktu Respons** | Proses persetujuan secepat mungkin untuk menghindari hambatan alur kerja |
| **Delegasi untuk Ketidakhadiran** | Siapkan delegasi jika Anda tidak bisa memproses persetujuan |
| **Cek Pemantauan Persetujuan** | Manajer bisa memantau persetujuan jatuh tempo via dasbor Pemantauan Persetujuan |

---

## FAQ

**Q: Apa yang terjadi jika saya menyetujui permintaan di langkah terakhir?**

Dokumen berstatus **Disetujui Penuh** dan alur persetujuan selesai. Dokumen akan diproses sesuai aksi berikutnya yang ditentukan (misal: Pesanan Pembelian berubah ke status `Confirmed`, Tagihan Pemasok berubah ke `Approved`).

**Q: Bisakah saya mengubah persetujuan setelah menolak?**

**Tidak.** Penolakan bersifat final. Pemohon harus mengubah dokumen dan mengirim ulang permintaan persetujuan baru.

**Q: Bagaimana jika ada SLA setujui otomatis?**

Alur Persetujuan bisa dikonfigurasi dengan **SLA (Service Level Agreement)**. Jika penyetuju tidak merespons dalam waktu tertentu, sistem bisa menyetujui permintaan otomatis. Pengaturan ini dikonfigurasi per langkah di Alur Persetujuan.

**Q: Apakah saya bisa menyetujui dokumen yang bukan milik cabang saya?**

Tergantung konfigurasi Alur Persetujuan. Jika Alur Persetujuan tidak membatasi cabang, penyetuju bisa menyetujui dokumen dari cabang lain. Jika ada filter cabang, hanya penyetuju di cabang yang sama yang bisa memproses.

**Q: Bagaimana cara melihat riwayat persetujuan yang sudah saya proses?**

1. Buka tab **Disetujui** atau **Ditolak** di Persetujuan Saya.
2. Semua permintaan yang sudah Anda proses ditampilkan di sana.
3. Untuk riwayat lengkap semua persetujuan di sistem, buka **Jejak Audit Persetujuan**.

**Q: Apa yang terjadi jika pemohon membatalkan dokumen saat masih menunggu?**

Permintaan persetujuan berstatus **Dibatalkan**. Permintaan tidak lagi muncul di kotak masuk penyetuju. Penyetuju tidak bisa menyetujui/menolak dokumen yang sudah dibatalkan.

**Q: Bisakah satu dokumen memiliki lebih dari satu Alur Persetujuan?**

**Ya.** Alur Persetujuan bisa dikonfigurasi dengan **Conditions (JSON)** untuk memilih alur yang berbeda berdasarkan kriteria tertentu. Contoh:
- Nominal PO > 10M: persetujuan 3 level.
- Nominal PO < 10M: persetujuan 2 level.

**Q: Bagaimana cara mengecek apakah saya adalah penyetuju untuk dokumen tertentu?**

Buka **Pemantauan Persetujuan** (`/approval-monitoring`). Dasbor menampilkan ringkasan persetujuan dan Anda bisa filter berdasarkan penyetuju. Jika Anda terdaftar sebagai penyetuju, permintaan akan muncul di kotak masuk Persetujuan Saya.

**Q: Bagaimana cara menambahkan komentar saat menyetujui atau menolak?**

Saat Anda klik tombol Setujui atau Tolak, dialog konfirmasi muncul dengan kolom komentar. Isi komentar yang jelas — ini akan tercatat di jejak audit dan membantu pemohon memahami keputusan Anda.

**Q: Apakah notifikasi dikirim saat ada permintaan persetujuan baru?**

Ya, untuk penyetuju yang ditunjuk pada langkah Alur Persetujuan. Notifikasi dalam aplikasi muncul di ikon lonceng **Notifikasi** pada header atas; klik **Buka** untuk menuju halaman Persetujuan Saya (`/my-approvals`). Email dan notifikasi push ke aplikasi seluler hanya terkirim bila email keluar (SMTP) atau layanan push sudah disiapkan pada instalasi Anda, jadi jangan mengandalkannya sebagai satu-satunya pengingat. Tetap periksa tab **Menunggu Persetujuan Saya** dan dasbor Pemantauan Persetujuan secara rutin.

**Q: Apa yang harus dilakukan jika saya tidak sengaja menolak dokumen?**

Hubungi pemohon untuk mengajukan ulang (kirim ulang) dokumen. Anda tidak bisa membatalkan penolakan. Pemohon harus merevisi dokumen jika diperlukan dan mengirim ulang permintaan persetujuan baru.

---

> **Butuh bantuan?** Hubungi administrator sistem jika Anda tidak bisa mengakses Persetujuan Saya, memerlukan izin akses persetujuan tambahan, atau mengalami masalah dengan konfigurasi Alur Persetujuan.
