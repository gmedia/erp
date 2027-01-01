# Panduan: RFQ Pembelian dan Perbandingan Penawaran

## Gambaran Umum

Halaman **RFQ Pembelian** (`/purchase-rfqs`) dipakai untuk meminta penawaran dari beberapa pemasok sekaligus,
membandingkan harga dan waktu kirim secara berdampingan, lalu menetapkan pemenang yang otomatis dibuatkan draft
**Pesanan Pembelian** (Purchase Order).

Satu RFQ berisi header (nomor, judul, mata uang, jatuh tempo), daftar **item** yang diminta, dan daftar **pemasok
yang diundang**. Setiap pemasok dapat mengisi penawaran per item (harga satuan, waktu kirim, tanggal berlaku, catatan).

## Izin akses

| Izin | Kegunaan |
|---|---|
| `purchase_rfq` | Melihat daftar, rincian, dan matriks perbandingan |
| `purchase_rfq.create` | Membuat RFQ draft |
| `purchase_rfq.edit` | Mengubah RFQ draft, mengirim RFQ, mencatat penawaran, dan membatalkan RFQ |
| `purchase_rfq.award` | Menetapkan pemasok pemenang dan membuat draft Pesanan Pembelian |
| `purchase_rfq.delete` | Menghapus RFQ yang masih draft |

Pengguna yang dibatasi satu cabang hanya melihat RFQ dan rujukan data dari cabangnya. Rujukan pemasok, produk,
permintaan pembelian, atau gudang milik cabang/perusahaan lain ditolak.

## Langkah-langkah

1. Klik **RFQ Baru**, isi judul dan jatuh tempo, lalu tambahkan minimal satu item dan satu pemasok yang diundang.
   Nomor RFQ boleh dikosongkan; sistem membuat nomor `RFQ-YYYY-NNNN` per perusahaan secara otomatis.
2. Simpan draft. Draft masih dapat diubah atau dihapus.
3. Buka detail RFQ, lalu klik **Kirim RFQ**. Status berubah dari `draft` menjadi `terkirim` dan pemasok tercatat
   diundang pada waktu pengiriman.
4. Catat penawaran pemasok melalui tombol **Input Penawaran** pada kolom pemasok di matriks perbandingan.
   Setelah penawaran pertama dicatat, status RFQ berubah menjadi `evaluasi`.

## Perbandingan Penawaran

Matriks perbandingan menampilkan item pada baris dan pemasok pada kolom:

- **Harga satuan terendah** per item ditandai pada penawaran dengan nilai terendah.
- **Waktu kirim tercepat** per item ditandai pada penawaran dengan `lead_time_days` terkecil.
- **Penawaran lengkap** berarti pemasok sudah memberi penawaran untuk seluruh item RFQ.
- **Direkomendasikan** diberikan kepada pemasok dengan penawaran lengkap dan total nilai terendah. Bila total sama,
  waktu kirim tercepat menjadi penentu.

Semua perhitungan total memakai aritmetika desimal (BCMath), bukan pembulatan floating point.

## Menetapkan Pemenang (Award)

1. Klik **Tetapkan Pemenang**, pilih pemasok pemenang dan gudang tujuan, lalu lengkapi tanggal pesanan bila perlu.
2. Sistem memastikan seluruh item terpilih memiliki penawaran dari pemasok pemenang dan item memiliki produk serta
   satuan.
3. Dalam satu transaksi, sistem membuat draft **Pesanan Pembelian** baru berisi item dan harga dari penawaran
   pemenang, menandai penawaran terpilih, lalu mengubah status RFQ menjadi `dimenangkan`.
4. Tautan **Buka Pesanan Pembelian** menuju draft PO tersebut. Award hanya dapat dilakukan sekali.

## Pembatalan

RFQ berstatus `draft`, `terkirim`, atau `evaluasi` dapat dibatalkan dengan alasan pembatalan. RFQ yang sudah
`dimenangkan` atau `dibatalkan` tidak dapat dibatalkan lagi. RFQ yang masih draft juga dapat dihapus permanen.
