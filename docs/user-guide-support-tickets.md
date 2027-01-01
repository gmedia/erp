# Panduan: Tiket Dukungan Pelanggan

## Gambaran Umum

Halaman **Tiket Dukungan** (`/support-tickets`) membantu tim layanan pelanggan dan back-office mencatat, menugaskan, memantau SLA, dan menindaklanjuti keluhan atau pertanyaan pelanggan secara terpusat. Setiap tiket memiliki nomor otomatis (`TKT-YYYY-XXXXXX`), dapat dikaitkan dengan pelanggan, faktur pelanggan, atau pesanan penjualan, serta mendukung catatan internal dan balasan yang terlihat pelanggan.

Modul ini berjalan mandiri di dalam ERP dan portal pelanggan tanpa memerlukan integrasi email atau WhatsApp eksternal.

## Izin Akses

| Izin | Kegunaan |
|---|---|
| `support_ticket` | Melihat daftar dan rincian tiket dukungan |
| `support_ticket.create` | Membuat tiket dukungan baru |
| `support_ticket.manage` | Mengubah, menghapus tiket berstatus Terbuka, memindahkan status, dan menulis balasan atau catatan internal |

Pengguna yang dibatasi satu cabang hanya dapat melihat dan mengelola tiket pada cabangnya. Tiket dari perusahaan atau cabang lain tidak pernah ditampilkan.

Setelah upgrade pada instalasi yang sudah berjalan, izin dibuat oleh migrasi tanpa diberikan otomatis ke peran mana pun. Admin menetapkannya melalui halaman **Izin Akses**. Bila menu belum tampil di sidebar, jalankan `php artisan db:seed --class=MenuSeeder --force` lalu muat ulang browser.

## Prioritas dan SLA

Target waktu tanggapan pertama dan penyelesaian dihitung otomatis berdasarkan prioritas saat tiket dibuat:

| Prioritas | Tanggapan Pertama | Penyelesaian |
|---|---|---|
| Mendesak (`urgent`) | 2 jam | 8 jam |
| Tinggi (`high`) | 4 jam | 24 jam |
| Normal (`normal`) | 8 jam | 48 jam |
| Rendah (`low`) | 24 jam | 72 jam |

Indikator **Status SLA**:
- **Tepat Waktu** (`on_track`): sisa waktu masih di atas 25% dari jendela target aktif.
- **Mendekati Batas** (`approaching`): sisa waktu 25% atau kurang dari target aktif.
- **Terlambat** (`overdue`): target tanggapan pertama atau penyelesaian sudah terlewati.
- **Tercapai** (`met`): tiket telah selesai atau ditutup sebelum batas waktu SLA.

Waktu tanggapan pertama (`first_responded_at`) dicatat otomatis pada balasan staf pertama yang **bukan** catatan internal.

## Alur Status Tiket

Status tiket mengikuti alur berikut:
- **Terbuka** (`open`) → Sedang Diproses, Menunggu Pelanggan, Selesai, atau Ditutup.
- **Sedang Diproses** (`in_progress`) → Menunggu Pelanggan, Selesai, atau Ditutup.
- **Menunggu Pelanggan** (`waiting_customer`) → Sedang Diproses, Selesai, atau Ditutup.
- **Selesai** (`resolved`) → Sedang Diproses (buka ulang) atau Ditutup.
- **Ditutup** (`closed`) → status akhir; tiket tidak dapat diubah atau dibalas lagi.

Hanya tiket berstatus **Terbuka** yang dapat dihapus.

## Percakapan dan Catatan Internal

Di halaman rincian tiket, percakapan dipisahkan menjadi dua bagian:
1. **Percakapan Pelanggan**: balasan staf yang terlihat oleh pelanggan dan balasan dari portal pelanggan.
2. **Catatan Internal**: diskusi internal antar staf yang **tidak pernah** dikirim atau ditampilkan ke portal pelanggan.

## Portal Pelanggan

Pelanggan yang memiliki akun portal aktif dapat melihat daftar tiket miliknya sendiri, membuat tiket baru (opsional terkait faktur atau pesanan miliknya), dan mengirim balasan melalui endpoint `/api/portal/v1/customer/support-tickets`. Catatan internal dan tiket milik pelanggan lain selalu disembunyikan.
