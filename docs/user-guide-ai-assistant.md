# Panduan: Asisten AI

## Gambaran Umum

Asisten AI menjawab pertanyaan seputar ERP berdasarkan panduan penggunaan dan data yang
boleh Anda akses. Asisten dapat menjawab cara memakai fitur, mengambil ringkasan data
(misalnya saldo piutang atau status pesanan pembelian), dan menyiapkan **draf** dokumen.
Asisten **tidak pernah menyimpan dokumen sendiri**. Semua penyimpanan dilakukan Anda
di formulir masing-masing.

Asisten dibuka dari tombol **Tanya Asisten** di pojok layar. Riwayat percakapan tersimpan
dan dapat dibuka lagi dari menu **Asisten AI**.

## Akses & Izin

Asisten hanya menampilkan data yang sesuai hak akses Anda. Jika sebuah pertanyaan
memerlukan data yang tidak boleh Anda lihat, asisten menolak menjawab dengan data tersebut.

| Kondisi | Keterangan |
|---|---|
| Asisten dinonaktifkan | Tombol tidak tampil. Minta administrator mengaktifkannya di Pengaturan. |
| Mode panduan saja | Asisten hanya mencari panduan penggunaan, tanpa percakapan. |
| Mode percakapan | Anda dapat bertanya dan meminta draf sesuai hak akses. |

## Jenis Pertanyaan yang Dapat Dijawab

Asisten memiliki beberapa alat (tool) baca data. Beberapa contoh:

| Alat | Contoh pertanyaan |
|---|---|
| Ringkasan piutang dan utang (aging) | "Berapa total piutang yang sudah lewat jatuh tempo?" |
| Saldo piutang pelanggan | "Berapa sisa tagihan pelanggan ini?" |
| Saldo utang pemasok | "Berapa utang ke pemasok ini?" |
| Status pesanan pembelian | "Bagaimana status PO nomor ini?" |
| Stok di tangan | "Berapa stok produk ini di cabang saya?" |
| Pencarian aset | "Di mana lokasi aset dengan kode ini?" |
| Persetujuan saya | "Apa saja persetujuan yang menunggu saya?" |
| Permohonan kendaraan saya | "Bagaimana status permohonan kendaraan saya?" |
| Ringkasan konsolidasi grup (butuh izin `view_all_companies` dan `consolidation_report`) | "Bagaimana ringkasan konsolidasi grup?" |
| Tautan laporan | "Di mana laporan stok bulanan?" |
| Pencarian panduan | "Bagaimana cara membuat pesanan pembelian?" |

Jika jawaban memerlukan data yang tidak tersedia, asisten akan mengatakannya dan tidak
menebak angka.

## Draf Dokumen (Tanpa Simpan Otomatis)

Asisten dapat menyiapkan draf untuk dokumen berikut:

- Pesanan penjualan (**sales order**)
- Penawaran penjualan (**sales quotation**)
- Permintaan pembelian (**purchase request**)
- Permohonan kendaraan dinas (**vehicle loan**)

Alur kerjanya:

1. Minta asisten menyiapkan draf, misalnya "Buatkan draf pesanan penjualan untuk pelanggan ini".
2. Asisten menampilkan **kartu draf** berisi jenis dokumen, judul, ringkasan isian, dan
   peringatan bila ada.
3. Tekan **Buka Formulir & Tinjau**. Formulir terbuka dengan isian dari draf dan
   banner **"Diisi dari draf Asisten AI"** tampil di atasnya.
4. Periksa setiap isian. Ubah bila perlu.
5. Tekan **simpan** di formulir. Dokumen baru tersimpan hanya setelah Anda menekan simpan.

Catatan penting:

- Draf **tidak tersimpan** sampai Anda menekan simpan di formulir.
- Data draf hanya bertahan sekitar **5 menit** dan dihapus setelah formulir membacanya.
  Jika formulir sudah ditutup atau disegarkan, siapkan draf ulang.
- Bila kartu menampilkan peringatan, baca dan selesaikan sebelum menyimpan.

## Respons Bertahap (Streaming)

Jawaban asisten muncul bertahap saat dibuat, sehingga Anda tidak perlu menunggu
jawaban lengkap. Saat jawaban sedang diterima, tampil status **"Menerima jawaban..."**.

Jika koneksi terputus, aplikasi menyambung ulang secara otomatis. Bila pembaruan langsung
tidak tersedia di jaringan Anda, aplikasi memeriksa jawaban secara berkala dan tetap
menampilkan hasil akhirnya. Anda tidak perlu mengirim pertanyaan ulang.

Tombol **Batalkan** menghentikan jawaban yang sedang dibuat.

## Kuota Harian

Setiap pengguna memiliki kuota pemakaian asisten per hari. Sisa kuota tampil di atas
percakapan.

| Pemakaian | Tampilan |
|---|---|
| Di bawah 80% | Hanya sisa kuota. |
| 80% atau lebih | Muncul peringatan lembut: kuota harian sudah terpakai sekian persen dan akan segera habis. |
| 100% (habis) | Kolom pesan dikunci. Coba lagi besok hari. |

Peringatan 80% hanya memberi tahu; Anda masih dapat bertanya hingga kuota habis.
Jika kuota tanpa batas, peringatan tidak pernah muncul.

## Umpan Balik Jawaban

Setelah jawaban selesai, tekan ikon jempol **naik** atau **turun** untuk menilai jawaban.
Penilaian membantu administrator memperbaiki kualitas jawaban.

## Masalah Umum

| Gejala | Penyebab dan tindakan |
|---|---|
| Tombol Tanya Asisten tidak tampil | Asisten dinonaktifkan. Hubungi administrator. |
| Pesan "Kuota harian sudah habis" | Kuota Anda untuk hari ini sudah terpakai. Coba lagi besok. |
| Pesan "Asisten sedang sibuk" | Permintaan terlalu banyak dalam waktu singkat. Tunggu sebentar lalu coba lagi. |
| Formulir tidak terisi dari draf | Draf sudah lebih dari 5 menit atau sudah pernah dibuka. Minta asisten membuat draf ulang. |
| Jawaban tidak lengkap | Periksa koneksi, lalu buka ulang percakapan dari riwayat. |

## Terkait

- Panduan persetujuan: lihat panduan **Persetujuan** dan **Persetujuan Saya**.
- Panduan pesanan penjualan dan penawaran: lihat panduan terkait di menu **Penjualan**.
- Panduan permintaan pembelian dan permohonan kendaraan dinas.
