# Panduan: Kliring Antar Cabang

## Gambaran Umum

Kliring Antar Cabang adalah mekanisme yang memungkinkan **satu jurnal mencatat transaksi yang melibatkan lebih dari satu cabang** sambil tetap menjaga setiap cabang seimbang secara mandiri (debit = kredit per cabang).

Saat sebuah jurnal menyentuh dua cabang atau lebih, sistem **otomatis menyisipkan baris penyeimbang** ke akun kliring khusus `1999-IBC` (Inter-Branch Clearing) untuk setiap cabang yang tidak seimbang. Hasilnya:

- Setiap cabang punya laporan keuangan yang utuh dan seimbang sendiri.
- Saldo kliring antar cabang **saling meniadakan menjadi nol** di seluruh perusahaan.
- Di laporan per cabang, saldo kliring tampil sebagai **Due From** (piutang antar cabang) atau **Due To** (utang antar cabang).

> **Penting**: Fitur ini bekerja **transparan**. Untuk jurnal satu cabang (mayoritas transaksi), tidak ada perubahan apa pun — tidak ada baris kliring yang disisipkan.

---

## Konsep Kunci

| Istilah | Penjelasan |
|---------|------------|
| **Akun Kliring** | Akun dengan kode `1999-IBC` ("Inter-Branch Clearing"). Wajib ada di Versi COA tahun fiskal terkait. |
| **Cabang per Baris** | Setiap baris jurnal kini punya `branch_id` sendiri, terpisah dari cabang di bagian utama. |
| **Sisip Otomatis** | Sistem menambah baris kliring otomatis hanya jika satu jurnal menyentuh ≥ 2 cabang dan ada cabang yang belum seimbang. |
| **Due From** | Saldo kliring positif di sebuah cabang → cabang lain berutang ke cabang ini (disajikan sebagai **aset**). |
| **Due To** | Saldo kliring negatif di sebuah cabang → cabang ini berutang ke cabang lain (disajikan sebagai **liabilitas**). |

---

## Kapan Baris Kliring Disisipkan?

Sistem mengevaluasi setiap jurnal saat disimpan:

1. **Jurnal satu cabang** → tidak ada perubahan. Baris disimpan apa adanya.
2. **Jurnal multi-cabang yang sudah seimbang per cabang** → tidak ada perubahan (tidak perlu kliring).
3. **Jurnal multi-cabang dengan cabang tidak seimbang** → sistem menyisipkan satu baris `1999-IBC` per cabang yang netonya bukan nol, agar setiap cabang seimbang.

### Contoh

Kantor Pusat (Cabang A) membayar beban Rp 1.000.000 milik Cabang B dari kas Pusat:

```
Baris input:
  Beban Operasional (52000) — Cabang B   Debit  1.000.000
  Kas (11110)               — Cabang A   Kredit 1.000.000
```

Tanpa kliring, Cabang A neto -1.000.000 dan Cabang B neto +1.000.000 → tidak seimbang per cabang. Sistem otomatis menambahkan:

```
Baris hasil sisip otomatis:
  Beban Operasional (52000) — Cabang B    Debit  1.000.000
  Kas (11110)               — Cabang A    Kredit 1.000.000
  1999-IBC (Clearing)       — Cabang A    Debit  1.000.000   ← Due From B
  1999-IBC (Clearing)       — Cabang B    Kredit 1.000.000   ← Due To A
```

Sekarang:
- **Cabang A** seimbang: Kas keluar 1.000.000, diimbangi piutang kliring (Due From) 1.000.000.
- **Cabang B** seimbang: Beban 1.000.000, diimbangi utang kliring (Due To) 1.000.000.
- **Seluruh perusahaan**: saldo `1999-IBC` = +1.000.000 (A) − 1.000.000 (B) = **0**.

---

## Cara Pakai (Membuat Jurnal Multi-Cabang)

### Entri Jurnal

1. Buka menu **Jurnal Umum** → klik **Tambah**.
2. Isi bagian utama seperti biasa (Tanggal, Deskripsi, Tahun Fiskal, dll).
3. Klik **Tambah Baris** untuk membuka dialog baris.
4. Di dialog baris terdapat **dua pilihan penting**:
   - **Akun** — akun yang dipakai.
   - **Cabang** — cabang untuk baris ini (boleh berbeda dari cabang baris lain).
5. Isi Debit/Kredit, lalu Simpan baris.
6. Ulangi untuk baris dengan cabang berbeda jika diperlukan.
7. Klik **Simpan** — jika jurnal menyentuh > 1 cabang dan ada yang belum seimbang, baris `1999-IBC` muncul otomatis setelah disimpan.

> **Tidak perlu menambah baris `1999-IBC` secara manual.** Jika Anda menambahkannya manual, sistem akan menghapus dan menghitung ulang versinya sendiri agar konsisten.

### Jurnal Berulang

Pola yang sama berlaku untuk **Jurnal Berulang** — dialog baris jurnal berulang juga punya pemilih **Cabang** per baris. Saat jurnal berulang dieksekusi, sisip otomatis kliring berjalan sama seperti jurnal biasa.

### Rekonsiliasi Bank

Bagian utama **Rekonsiliasi Bank** kini punya kolom **Cabang** untuk menetapkan cabang rekonsiliasi. Jurnal yang dihasilkan mengikuti aturan kliring yang sama jika menyentuh lebih dari satu cabang.

---

## Membaca Laporan Per Cabang

Semua laporan keuangan inti memfilter berdasarkan **cabang per baris**, bukan cabang di bagian utama. Saat Anda memfilter laporan ke satu cabang:

| Laporan | Perilaku saldo kliring |
|---------|------------------------|
| **Neraca Saldo** | Baris `1999-IBC` muncul dengan saldo neto cabang tersebut. Debit = Kredit tetap terjaga. |
| **Neraca** | Saldo `1999-IBC` **diklasifikasi ulang otomatis**: neto positif → **Due From (Aset)**, neto negatif → **Due To (Liabilitas)**. Aset = Liabilitas + Ekuitas tetap seimbang. |
| **Laba Rugi** | Beban/pendapatan muncul di cabang sesuai `branch_id` baris, bukan cabang di bagian utama. |
| **Buku Besar** | Mutasi `1999-IBC` per cabang dapat ditelusuri per jurnal. |

> **Seluruh perusahaan** (tanpa filter cabang): saldo `1999-IBC` selalu **nol** karena Due From satu cabang meniadakan Due To cabang lain.

---

## Validasi & Pengaman Otomatis

| Validasi | Penjelasan |
|----------|------------|
| **Pengaman keseimbangan per cabang** | Setelah sisip otomatis, sistem memastikan setiap cabang neto = 0. Jika gagal, jurnal ditolak. |
| **Cabang wajib saat multi-cabang** | Jika jurnal multi-cabang punya baris tanpa cabang (`branch_id` kosong), penyimpanan ditolak dengan pesan jelas. |
| **Akun kliring wajib ada** | Jika `1999-IBC` belum ada di Versi COA tahun fiskal terkait, jurnal multi-cabang ditolak. Pastikan seeder akun kliring sudah dijalankan. |
| **Resolusi per Versi COA** | Akun kliring di-resolve berdasarkan **kode** `1999-IBC` pada Versi COA aktif tahun fiskal, bukan ID hardcode. |

---

## Pemantauan Otomatis

Sistem menjalankan pemantauan terjadwal untuk mendeteksi jurnal lintas cabang:

- **Perintah**: `journals:detect-cross-branch --posted-only`
- **Jadwal**: otomatis setiap **Senin pukul 06:00**.
- **Perilaku**: jika ditemukan jurnal multi-cabang ekonomis, sistem menulis `Log::warning` ("Cross-branch journals detected by scheduled monitor.") berisi jumlah entri multi-cabang, baris kliring, dan baris tanpa cabang — agar muncul di log/Sentry. Jika nol, monitor diam.

Untuk pengecekan manual kapan saja:

```bash
sail artisan journals:detect-cross-branch            # semua entri
sail artisan journals:detect-cross-branch --posted-only   # hanya yang sudah diposting
sail artisan journals:detect-cross-branch --limit=50      # batasi contoh yang ditampilkan
```

---

## Tips & Praktik Terbaik

1. **Biarkan sistem yang menyisipkan kliring** — jangan menambah baris `1999-IBC` manual; sistem menghitung ulang otomatis.
2. **Tetapkan Cabang di setiap baris** untuk jurnal yang menyentuh lebih dari satu cabang — baris tanpa cabang akan ditolak pada konteks multi-cabang.
3. **Gunakan Neraca per cabang** untuk melihat posisi Due From / Due To antar cabang.
4. **Pastikan akun `1999-IBC` sudah di-seed** di setiap Versi COA tahun fiskal sebelum mencatat transaksi antar cabang.
5. **Pantau log peringatan mingguan** sebagai sinyal bahwa volume transaksi antar cabang mulai material.
6. **Untuk transaksi satu cabang**, tidak ada yang berubah — fitur ini sepenuhnya transparan.

---

## FAQ

**Q: Apakah saya harus mengubah cara mencatat jurnal satu cabang?**
A: Tidak. Untuk jurnal yang hanya menyentuh satu cabang, tidak ada baris kliring yang disisipkan dan perilaku sama persis seperti sebelumnya.

**Q: Mengapa muncul baris `1999-IBC` yang tidak saya buat?**
A: Itu baris penyeimbang otomatis karena jurnal Anda menyentuh lebih dari satu cabang. Baris ini menjaga setiap cabang tetap seimbang.

**Q: Apa beda Due From dan Due To?**
A: Due From = cabang lain berutang ke cabang ini (aset). Due To = cabang ini berutang ke cabang lain (liabilitas). Keduanya adalah dua sisi dari saldo kliring yang sama dan saling meniadakan di seluruh perusahaan.

**Q: Jurnal multi-cabang saya ditolak. Kenapa?**
A: Kemungkinan: (1) ada baris tanpa cabang pada jurnal multi-cabang, atau (2) akun `1999-IBC` belum ada di Versi COA tahun fiskal terkait. Periksa kedua hal tersebut.

**Q: Bagaimana cara tahu apakah ada transaksi antar cabang di sistem?**
A: Jalankan `sail artisan journals:detect-cross-branch`, atau cek log peringatan mingguan dari monitor terjadwal.

**Q: Apa itu Kliring Antar Cabang secara sederhana?**
A: Mekanisme yang membuat satu jurnal bisa mencatat transaksi lintas cabang sambil menjaga setiap cabang tetap seimbang sendiri. Sistem otomatis menambah baris penyeimbang ke akun kliring `1999-IBC` saat sebuah jurnal menyentuh dua cabang atau lebih.

**Q: Bagaimana cara membuat jurnal yang melibatkan dua cabang?**
A: Buka Entri Jurnal → Tambah, isi bagian utama, lalu klik Tambah Baris. Pada dialog baris pilih Akun dan Cabang untuk masing-masing baris (boleh berbeda cabang). Setelah Simpan, baris `1999-IBC` muncul otomatis jika ada cabang yang belum seimbang.

**Q: Apakah saya perlu menambahkan baris akun kliring `1999-IBC` secara manual?**
A: Tidak. Sistem yang menyisipkannya otomatis. Bahkan jika Anda menambahkannya manual, sistem akan menghapus dan menghitung ulang versinya sendiri agar konsisten.

**Q: Kapan tepatnya baris kliring otomatis muncul?**
A: Hanya saat satu jurnal menyentuh dua cabang atau lebih DAN ada cabang yang neto debit/kreditnya belum nol. Jurnal satu cabang dan jurnal multi-cabang yang sudah seimbang per cabang tidak mendapat baris kliring.

**Q: Mengapa saya harus mengisi Cabang di setiap baris jurnal?**
A: Karena saldo dan laporan dihitung per cabang baris, bukan cabang di bagian utama. Pada jurnal multi-cabang, baris tanpa cabang (`branch_id` kosong) akan ditolak agar saldo per cabang tetap akurat.

**Q: Di mana saya bisa melihat posisi Due From dan Due To antar cabang?**
A: Pada Neraca yang difilter per cabang. Saldo `1999-IBC` diklasifikasi ulang otomatis: neto positif tampil sebagai Due From (aset), neto negatif sebagai Due To (liabilitas).

**Q: Mengapa saldo `1999-IBC` di seluruh perusahaan selalu nol?**
A: Karena Due From di satu cabang selalu diimbangi Due To di cabang lawan. Saat laporan dilihat tanpa filter cabang, kedua sisi saling meniadakan sehingga netonya nol.

**Q: Apakah Jurnal Berulang dan Rekonsiliasi Bank juga mendukung antar cabang?**
A: Ya. Dialog baris Jurnal Berulang punya pemilih Cabang per baris, dan saat dieksekusi sisip otomatis kliring berjalan sama. Rekonsiliasi Bank punya kolom Cabang di bagian utama, dan jurnal hasilnya mengikuti aturan kliring yang sama.

**Q: Jurnal multi-cabang saya ditolak dengan pesan akun kliring tidak ditemukan. Apa solusinya?**
A: Akun `1999-IBC` belum ada di Versi COA tahun fiskal terkait. Pastikan seeder akun kliring sudah dijalankan untuk Versi COA aktif pada tahun fiskal tersebut, lalu coba simpan ulang.

**Q: Apakah fitur ini memengaruhi transaksi satu cabang yang sudah saya catat selama ini?**
A: Tidak sama sekali. Untuk jurnal satu cabang tidak ada baris kliring yang disisipkan dan perilakunya identik seperti sebelumnya. Fitur ini sepenuhnya transparan untuk transaksi non-lintas-cabang.

**Q: Seberapa sering sistem memeriksa transaksi antar cabang secara otomatis?**
A: Monitor terjadwal berjalan otomatis setiap Senin pukul 06:00 menjalankan `journals:detect-cross-branch --posted-only`. Jika ditemukan jurnal multi-cabang, sistem menulis `Log::warning` agar muncul di log/Sentry; jika tidak ada, monitor diam.
