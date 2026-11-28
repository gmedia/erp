# Panduan: Jurnal Berulang

## Gambaran Umum

Jurnal Berulang adalah modul untuk mengelola jurnal berulang yang dijadwalkan secara otomatis. Modul ini memungkinkan Anda membuat templat jurnal yang akan dieksekusi secara berkala (harian, mingguan, bulanan, triwulanan, atau tahunan) tanpa perlu membuat jurnal manual setiap periode.

Modul ini digunakan untuk:
- Mencatat beban rutin seperti sewa, gaji, dan utilitas
- Membuat amortisasi dan penyusutan berkala
- Menjadwalkan alokasi biaya antar departemen
- Mengotomatisasi jurnal penyesuaian akhir periode

Setiap jurnal berulang memiliki:
- **Nama**: Nama jurnal berulang
- **Frekuensi**: Frekuensi eksekusi (Harian, Mingguan, Bulanan, Triwulanan, Tahunan)
- **Tanggal Eksekusi Berikutnya**: Tanggal eksekusi berikutnya
- **Posting Otomatis**: Opsi posting otomatis ke buku besar
- **Templat Referensi**: Templat untuk membuat nomor referensi otomatis
- **Templat Deskripsi**: Templat untuk membuat deskripsi jurnal
- **Baris**: Daftar baris jurnal (akun, debit, kredit, memo, cabang)
- **Status**: Aktif atau Tidak Aktif

Sistem secara otomatis menjalankan jurnal yang jatuh tempo setiap hari melalui penjadwal `recurring-journals:execute`. Anda juga dapat menjalankan jurnal secara manual kapan saja.

## Menu & Navigasi

| Menu | URL | Izin Akses / Fungsi |
|------|-----|----------------------|
| Jurnal Berulang | `/recurring-journals` | `recurring_journal` — Melihat daftar jurnal berulang |
| Tambah | Tombol "Tambah" di bilah alat | `recurring_journal.create` — Membuat jurnal berulang baru |
| Lihat Rincian | Klik ikon mata pada baris | `recurring_journal` — Melihat rincian jurnal |
| Ubah | Klik ikon pensil pada baris | `recurring_journal.edit` — Mengubah jurnal |
| Hapus | Klik ikon sampah pada baris | `recurring_journal.delete` — Menghapus jurnal |
| Ekspor | Tombol "Ekspor" di bilah alat | `recurring_journal` — Mengekspor data ke Excel |
| Jalankan | Tombol di dialog rincian / endpoint API | `recurring_journal` — Menjalankan jurnal secara manual |

---

## 1. Melihat Daftar Jurnal Berulang

Halaman utama menampilkan tabel semua jurnal berulang dengan kolom:

| Kolom | Keterangan | Dapat Diurutkan |
|-------|------------|-----------------|
| Name | Nama jurnal berulang | Ya |
| Frequency | Frekuensi (Harian/Mingguan/Bulanan/Triwulanan/Tahunan) | Ya |
| Next Run Date | Tanggal eksekusi berikutnya | Ya |
| Total Amount | Total nilai debit | Ya |
| Auto Post | Status posting otomatis (Ya/Tidak) | Ya |
| Is Active | Status aktif (Aktif/Tidak Aktif) | Ya |
| Created At | Tanggal pembuatan | Ya |

### 1.1 Menggunakan Filter

Tersedia tiga filter untuk memudahkan pencarian:

- **Pencarian**: Cari berdasarkan nama atau deskripsi jurnal
- **Frekuensi**: Filter berdasarkan frekuensi (Harian, Mingguan, Bulanan, Triwulanan, Tahunan)
- **Status**: Filter berdasarkan status (Aktif atau Tidak Aktif)

### 1.2 Mengurutkan Data

Klik judul kolom yang dapat diurutkan untuk mengurutkan data naik atau turun. Kolom yang dapat diurutkan: Name, Frequency, Next Run Date, Total Amount, Auto Post, Is Active, Created At.

### 1.3 Mengekspor Data

1. Klik tombol **Ekspor** di bilah alat atas
2. Sistem akan mengunduh file Excel berisi data jurnal berulang sesuai filter aktif
3. Kolom ekspor meliputi: ID, Name, Frequency, Next Run Date, Last Run Date, Total Amount, Auto Post, Active, Fiscal Year, Created By

---

## 2. Menambah Jurnal Berulang Baru

### 2.1 Membuka Formulir Tambah

1. Klik tombol **Tambah** di bilah alat
2. Formulir tambah jurnal berulang akan muncul

### 2.2 Mengisi Bagian Utama Jurnal

Isi kolom berikut:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Name | Nama jurnal berulang (maks. 255 karakter) | Ya |
| Frequency | Pilih frekuensi: Harian, Mingguan, Bulanan, Triwulanan, Tahunan | Ya |
| Next Run Date | Tanggal eksekusi pertama/berikutnya | Ya |
| Auto Post | Centang jika jurnal hasil eksekusi langsung diposting | Tidak |
| Is Active | Centang untuk mengaktifkan jadwal | Tidak (bawaan: aktif) |
| Reference Template | Templat nomor referensi (contoh: `RJ-{YYYY}-{MM}-{DD}`) | Tidak |
| Description Template | Templat deskripsi jurnal | Ya |

**Catatan tentang templat**:
- `{YYYY}` akan diganti dengan tahun saat eksekusi
- `{MM}` akan diganti dengan bulan saat eksekusi
- `{DD}` akan diganti dengan tanggal saat eksekusi
- Contoh: Templat `RJ-{YYYY}-{MM}-{DD}` akan menghasilkan `RJ-2026-06-22`

### 2.3 Menambah Baris Jurnal

1. Klik tombol **Tambah Baris** di bagian Baris Jurnal
2. Dialog formulir baris akan muncul

Isi kolom pada dialog:

| Kolom | Keterangan | Wajib |
|-------|------------|-------|
| Account | Pilih akun dari Bagan Akun (hanya akun aktif tanpa sub-akun) | Ya |
| Branch | Pilih cabang terkait (jika multi-cabang) | Tidak |
| Debit | Nilai debit (minimal 0) | Tidak (bawaan: 0) |
| Credit | Nilai kredit (minimal 0) | Tidak (bawaan: 0) |
| Memo | Catatan tambahan untuk baris ini | Tidak |

3. Klik **Simpan** untuk menambahkan baris
4. Ulangi langkah ini untuk setiap baris jurnal (minimal 1 baris)

### 2.4 Menyeimbangkan Jurnal

Sistem akan otomatis menghitung total debit dan kredit. Indikator keseimbangan menunjukkan:
- **Seimbang**: Total debit = total kredit, tombol Kirim aktif
- **Tidak Seimbang**: Total debit != total kredit, peringatan ditampilkan

> **Penting**: Jurnal tidak dapat disimpan hingga total debit sama dengan total kredit. Ini adalah prinsip double-entry bookkeeping.

### 2.5 Menyimpan Jurnal

1. Pastikan jurnal sudah seimbang (total debit = total kredit)
2. Klik tombol **Kirim**
3. Jurnal berulang akan tersimpan dan siap dijalankan sesuai jadwal

### 2.6 Mengelola Baris Jurnal

Setelah menambah baris, Anda dapat:
- **Ubah**: Klik ikon pensil pada baris yang ingin diubah
- **Hapus**: Klik ikon sampah pada baris yang ingin dihapus
- **Total**: Bagian bawah tabel menampilkan total debit dan total kredit

---

## 3. Melihat Rincian Jurnal Berulang

### 3.1 Membuka Dialog Rincian

1. Klik ikon **mata** (Lihat) pada baris jurnal yang ingin dilihat
2. Dialog rincian akan menampilkan informasi lengkap

### 3.2 Informasi yang Ditampilkan

Dialog rincian menampilkan:

| Kolom | Keterangan |
|-------|------------|
| Name | Nama jurnal berulang |
| Frequency | Frekuensi eksekusi |
| Next Run Date | Tanggal eksekusi berikutnya |
| Last Run Date | Tanggal eksekusi terakhir (atau "-" jika belum pernah) |
| Auto Post | Status posting otomatis (Ya/Tidak) |
| Status | Aktif atau Tidak Aktif |
| Total Amount | Total nilai debit |
| Description | Deskripsi jurnal (templat yang sudah dirender) |

**Tabel Baris**: Daftar baris jurnal dengan kolom:
- Account (kode dan nama akun)
- Debit
- Credit
- Memo

**Bagian Bawah**: Total Debit dan Total Credit

---

## 4. Mengubah Jurnal Berulang

### 4.1 Langkah Ubah

1. Klik ikon **pensil** (Ubah) pada baris jurnal yang ingin diubah
2. Formulir ubah akan muncul dengan data jurnal yang sudah terisi
3. Ubah kolom bagian utama atau baris jurnal sesuai kebutuhan

### 4.2 Perilaku Ubah Baris

Saat mengubah, sistem akan:
- Mengganti seluruh baris jurnal (hapus semua baris lama + buat baris baru)
- Menghitung ulang total_amount secara otomatis
- Memvalidasi keseimbangan debit-kredit

4. Pastikan jurnal tetap seimbang
5. Klik **Kirim** untuk menyimpan perubahan

---

## 5. Menghapus Jurnal Berulang

### 5.1 Langkah Hapus

1. Klik ikon **sampah** (Hapus) pada baris jurnal yang ingin dihapus
2. Konfirmasi penghapusan pada dialog yang muncul
3. Jurnal dan seluruh barisnya akan dihapus permanen dari sistem

> **Peringatan**: Penghapusan bersifat permanen dan tidak dapat dibatalkan. Sistem akan menghapus semua baris jurnal terlebih dahulu, kemudian menghapus jurnal itu sendiri.

---

## 6. Menjalankan Jurnal Berulang

### 6.1 Eksekusi Otomatis

Sistem menjalankan penjadwal `recurring-journals:execute` setiap hari secara otomatis. Penjadwal akan:
1. Mencari semua jurnal yang jatuh tempo
2. Jurnal dianggap jatuh tempo jika: `is_active = true` DAN `next_run_date <= hari ini` DAN (`end_date` kosong ATAU `end_date >= hari ini`)
3. Menjalankan setiap jurnal yang jatuh tempo
4. Membuat Entri Jurnal baru untuk setiap jurnal
5. Memperbarui `last_run_date` ke hari ini
6. Memajukan `next_run_date` berdasarkan frekuensi

### 6.2 Eksekusi Manual

Anda dapat menjalankan jurnal secara manual melalui API endpoint:
- Endpoint: `POST /api/recurring-journals/{id}/execute`
- Hanya dapat dilakukan jika jurnal dalam status Aktif

### 6.3 Hasil Eksekusi

Saat jurnal dijalankan:
- Entri Jurnal baru dibuat dengan tipe `recurring`
- Nomor Entri dibuat otomatis dengan format `RJ-YYYYmmddHHiiss-NNN`
- Jika `auto_post = true`: status entri jurnal langsung **Diposting**
- Jika `auto_post = false`: status entri jurnal **Draf**
- `last_run_date` diperbarui ke tanggal eksekusi
- `next_run_date` dimajukan sesuai frekuensi:
  - Harian → +1 hari
  - Mingguan → +1 minggu
  - Bulanan → +1 bulan
  - Triwulanan → +1 kuartal
  - Tahunan → +1 tahun

### 6.4 Batas Akhir (End Date)

Jika jurnal memiliki `end_date`:
- Jurnal tidak akan dijalankan lagi setelah `next_run_date` melewati `end_date`
- Jurnal akan otomatis dikeluarkan dari daftar jatuh tempo

---

## 7. Validasi dan Aturan Bisnis

### 7.1 Double-Entry Bookkeeping

Setiap jurnal berulang harus memenuhi prinsip double-entry:
- Total Debit = Total Kredit (diperiksa dengan presisi 2 desimal)
- Setiap baris memiliki setidaknya satu nilai (debit atau kredit)
- Minimal 1 baris jurnal

### 7.2 Frekuensi dan Penjadwalan

| Frekuensi | Penambahan Tanggal Eksekusi Berikutnya |
|-----------|--------------------------|
| Harian | +1 hari |
| Mingguan | +1 minggu |
| Bulanan | +1 bulan |
| Triwulanan | +3 bulan |
| Tahunan | +1 tahun |

### 7.3 Posting Otomatis

- Jika Posting Otomatis diaktifkan, entri jurnal hasil eksekusi akan langsung berstatus **Diposting**
- Jika tidak diaktifkan, entri jurnal akan berstatus **Draf** dan perlu diposting manual
- Posting Otomatis cocok untuk jurnal rutin yang sudah pasti kebenarannya

### 7.4 Templat Referensi

- Templat referensi mendukung placeholder `{YYYY}`, `{MM}`, `{DD}`
- Placeholder akan diganti dengan nilai aktual saat eksekusi
- Jika templat kosong, referensi akan kosong

### 7.5 Cabang

- Setiap baris jurnal dapat dikaitkan dengan cabang tertentu (opsional)
- Transaksi antar cabang akan ditangani oleh sistem Inter-Branch Clearing secara otomatis

---

## 8. Integrasi dengan Modul Lain

| Modul | Hubungan |
|-------|----------|
| Bagan Akun | Sumber daftar akun untuk baris jurnal |
| Tahun Fiskal | Referensi tahun fiskal jurnal |
| Cabang | Menetapkan cabang per baris jurnal |
| Entri Jurnal | Hasil eksekusi jurnal berulang |
| Buku Besar | Entri diposting tercatat di buku besar |
| Neraca Saldo | Entri diposting mempengaruhi saldo akun |
| Laporan Keuangan | Sumber data untuk laporan keuangan |

---

## FAQ & Tips

**Q: Apa perbedaan Jurnal Berulang dengan Entri Jurnal biasa?**

**J:** Jurnal Berulang adalah templat jurnal yang dijadwalkan berulang, sedangkan Entri Jurnal adalah jurnal satu kali. Jurnal Berulang akan otomatis membuat Entri Jurnal baru setiap kali dijalankan sesuai jadwal.

**Q: Bagaimana jika saya ingin menghentikan jurnal berulang sementara?**

**J:** Nonaktifkan jurnal dengan mengubah dan menghapus centang pada **Is Active**. Jurnal yang tidak aktif tidak akan dijalankan oleh penjadwal otomatis maupun manual.

**Q: Apakah bisa mengatur jurnal berulang dengan batas akhir?**

**J:** Ya. Isi kolom **End Date** pada formulir. Jurnal akan otomatis berhenti dijalankan setelah `next_run_date` melewati tanggal tersebut.

**Q: Bagaimana cara menjalankan jurnal sebelum jadwalnya?**

**J:** Gunakan API endpoint `POST /api/recurring-journals/{id}/execute` untuk menjalankan jurnal secara manual kapan saja, tanpa menunggu penjadwal otomatis.

**Q: Apa yang terjadi jika Posting Otomatis diaktifkan?**

**J:** Setiap Entri Jurnal yang dihasilkan dari eksekusi jurnal berulang akan langsung berstatus **Diposting** dan tercatat di buku besar. Jika tidak diaktifkan, entri jurnal akan berstatus **Draf** dan perlu diposting manual.

**Q: Mengapa tombol Kirim tidak aktif saat membuat jurnal baru?**

**J:** Tombol Kirim tidak aktif jika:
- Total debit tidak sama dengan total kredit
- Ada kolom wajib yang belum diisi (Name, Frequency, Next Run Date, Description Template)
- Jumlah baris jurnal kurang dari 1
- Ada baris jurnal yang belum memilih akun

**Q: Bagaimana cara menggunakan Templat Referensi?**

**J:** Isi kolom Templat Referensi dengan format yang diinginkan. Gunakan placeholder:
- `{YYYY}` untuk tahun
- `{MM}` untuk bulan
- `{DD}` untuk tanggal

Contoh: Templat `RJ-{YYYY}-{MM}-{DD}` akan menghasilkan nomor referensi seperti `RJ-2026-06-22` saat dijalankan.

**Q: Apakah jurnal berulang yang sudah dijalankan bisa dihapus?**

**J:** Ya, jurnal berulang dapat dihapus kapan saja. Namun perlu diperhatikan:
- Penghapusan hanya menghapus templat jurnal dan barisnya
- Entri Jurnal yang sudah dibuat dari eksekusi sebelumnya TIDAK akan terhapus
- Entri Jurnal yang sudah Diposting tetap ada di buku besar

**Q: Apa yang terjadi jika ada kesalahan pada baris jurnal setelah dijalankan?**

**J:** Jika entri jurnal hasil eksekusi sudah Diposting, buat jurnal pembalik (reversing entry) manual melalui modul Entri Jurnal. Jika masih Draf, Anda dapat mengubah entri jurnal tersebut langsung.

**Q: Tips penggunaan Jurnal Berulang yang efektif**

**J:** 
1. **Beri nama yang deskriptif**: Gunakan nama yang jelas seperti "Sewa Kantor Bulanan" atau "Penyusutan Kendaraan Tahunan"
2. **Gunakan Posting Otomatis dengan bijak**: Aktifkan hanya untuk jurnal yang sudah pasti benar dan tidak perlu tinjauan
3. **Manfaatkan templat**: Gunakan Templat Referensi dan Templat Deskripsi untuk konsistensi penamaan
4. **Set tanggal akhir untuk jurnal sementara**: Jika jurnal hanya berlaku untuk periode tertentu, isi tanggal akhir agar tidak lupa menonaktifkan
5. **Tinjau berkala**: Periksa daftar jurnal berulang secara berkala untuk memastikan tidak ada jurnal yang sudah tidak relevan
