# Panduan: Kontrabon & Giro Mundur

## Gambaran Umum

Modul **Kontrabon (Tukar Faktur)** dan **Giro Mundur (Post-Dated Check)** mengelola penagihan dan pembayaran non-tunai di luar jurnal umum biasa. Kontrabon adalah subledger tanpa posting GL yang menggeser jatuh tempo faktur atau tagihan ke tanggal kesepakatan, sedangkan Giro Mundur adalah siklus tiga tahap dengan jurnal statutori pada akun non-kas **11150** dan **21170** sesuai PSAK 2.

## Akses & Izin

- **`kontrabon`** — membuka dan mengekspor daftar Kontrabon.
- **`kontrabon.create`** — membuat draf Kontrabon baru.
- **`kontrabon.edit`** — mengubah draf, menandai selesai, dan membatalkan Kontrabon.
- **`kontrabon.delete`** — menghapus Kontrabon berstatus Draf.
- **`kontrabon.acknowledge`** — mengakui Kontrabon dan menggeser jatuh tempo dokumen terkait.
- **`post_dated_check`** — membuka dan mengekspor daftar Giro Mundur.
- **`post_dated_check.create`** — menerima giro pelanggan (AR) atau menerbitkan giro pemasok (AP).
- **`post_dated_check.edit`** — menyetor, mencairkan, atau menolak giro.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Kontrabon | `/finance/kontrabon` | Subledger tukar faktur dan sinkronisasi jatuh tempo |
| Post-Dated Checks | `/finance/post-dated-checks` | Siklus tiga tahap giro mundur |

## 1. Kontrabon (Tukar Faktur)

Kontrabon mengelompokkan satu atau beberapa faktur pelanggan atau tagihan pemasok yang masih terbuka ke dalam satu tanggal jatuh tempo kesepakatan. Kontrabon **tidak pernah memposting jurnal GL**. Saat Kontrabon diakui, sistem menyimpan `original_due_date` pada setiap dokumen, menggeser `due_date` ke `agreed_due_date`, dan memasang `active_kontrabon_id` agar laporan umur piutang/utang dan proyeksi arus kas mengikuti tanggal baru.

### Alur Utama

1. Buka menu **Kontrabon** lalu klik **Buat Kontrabon**.
2. Pilih **Arah** (`Piutang (AR)` atau `Utang (AP)`), lalu pilih pelanggan atau pemasok.
3. Isi **Jatuh Tempo Kesepakatan** dan pilih satu atau beberapa faktur/tagihan terbuka yang memenuhi syarat, lalu simpan sebagai draf.
4. Klik **Akui** pada baris Kontrabon untuk mengisi tanggal terima, jatuh tempo kesepakatan, nama penerima, dan nomor referensi.
5. Setelah seluruh dokumen terkait lunas, Kontrabon selesai otomatis atau dapat ditandai selesai melalui aksi **Tandai Selesai**.

### Sinkronisasi Jatuh Tempo (Zero-GL)

- **Draf** tidak mengubah dokumen terkait dan belum mengunci faktur atau tagihan.
- **Pengakuan** hanya menggeser `due_date` ke `agreed_due_date`, menyimpan `original_due_date` sekali, dan mengunci dokumen dari Kontrabon aktif lain melalui `active_kontrabon_id`.
- **Pembatalan** mengembalikan `due_date` ke `original_due_date` selama dokumen belum diselesaikan setelah pengakuan dan belum dipindah ke Kontrabon berikutnya.
- **Penyelesaian** terjadi ketika seluruh faktur atau tagihan terkait berstatus lunas; tidak ada jurnal GL yang dibuat oleh Kontrabon.

## 2. Giro Mundur (Post-Dated Check)

Giro Mundur mencatat cek atau bilyet giro bertanggal maju. Penerimaan giro pelanggan (AR) dan penerbitan giro pemasok (AP) direklasifikasi ke akun non-kas **11150 Post-Dated Checks Receivable** atau **21170 Post-Dated Checks Payable** sehingga belum diakui sebagai arus kas.

### Tahapan & Jurnal

| Tahap | Aksi | Perubahan Status | Jurnal Statutori |
|-------|------|------------------|------------------|
| 1 | Terima giro AR / terbitkan giro AP | `received` | Dr 11150 / Cr 11200 (AR) atau Dr 21100 / Cr 21170 (AP) |
| 1b | Setor giro AR ke bank untuk kliring | `received` → `deposited` | Tanpa jurnal GL |
| 2 | Giro cair | `received`/`deposited` → `cleared` | Dr Bank / Cr 11150 (AR) atau Dr 21170 / Cr Bank (AP) |
| 3 | Giro ditolak (bounce/tolak) | `received`/`deposited` → `bounced` | Jurnal pembalik atas jurnal Tahap 1; jurnal asli tetap tersimpan |

### Alur Utama

1. Buka menu **Post-Dated Checks** lalu klik **Terima / Terbitkan Giro**.
2. Pilih arah, pelanggan atau pemasok, isi nomor cek/bilyet, bank penerbit, tanggal terbit, tanggal jatuh tempo, mata uang, kurs, dan nominal giro.
3. Alokasikan nominal giro ke satu atau beberapa faktur atau tagihan terbuka dengan mata uang yang sama hingga total alokasi sama dengan nominal giro, lalu simpan.
4. Untuk giro piutang yang akan dikliring, klik **Setor ke Bank** dan isi tanggal setor serta akun bank tujuan.
5. Klik **Cairkan Giro** pada saat dana masuk ke bank, atau **Tolak (Bounce)** dengan tanggal dan alasan penolakan bila giro ditolak.
6. Buka **Lihat Detail** untuk melihat rincian alokasi dan tautan jurnal GL statutori tiap tahap (`received`, `cleared`, `bounced`).

### Dampak Batas Kredit & Pemulihan Tolakan

- Giro AR yang belum cair (`received` atau `deposited`) tetap membebani batas kredit pelanggan sebesar nilai faktur yang dialokasikan, tanpa perhitungan ganda dengan sisa faktur.
- Setelah giro **cair**, sisa faktur sudah lunas sehingga eksposur batas kredit berkurang.
- Saat giro **ditolak**, jurnal Tahap 1 dibalik, sisa faktur atau tagihan dipulihkan, dan status dokumen kembali `overdue` bila sudah melewati jatuh tempo atau `sent`/`confirmed` bila belum.
- Arus kas PSAK 2 baru diakui pada Tahap 2 (cair) karena akun 11150 dan 21170 bersifat non-kas (`is_cash_flow = false`).

Lihat juga [Panduan Piutang Usaha](./user-guide-accounts-receivable.md) dan [Panduan Utang Usaha](./user-guide-accounts-payable.md).
