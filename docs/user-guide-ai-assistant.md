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

Asisten memiliki **26 alat (tool)**: 22 alat baca data dan 4 alat pembuat draf (lihat bagian
**Draf Dokumen**). Setiap alat hanya aktif bila Anda memegang izin yang disebut pada kolom
**Izin yang dibutuhkan**; data juga dibatasi sesuai cabang dan perusahaan aktif Anda.

### Alat baca data

| Alat | Nama teknis | Izin yang dibutuhkan | Contoh pertanyaan |
|---|---|---|---|
| Tautan laporan | `report_link` | Salah satu izin laporan yang tersedia di katalog laporan | "Di mana laporan stok bulanan?" |
| Pencarian panduan | `search_user_guide` | Tanpa izin khusus | "Bagaimana cara membuat pesanan pembelian?" |
| Persetujuan saya | `my_pending_approvals` | Tanpa izin khusus (hanya milik Anda) | "Apa saja persetujuan yang menunggu saya?" |
| Permohonan kendaraan saya | `my_vehicle_loans` | `vehicle_loan` | "Bagaimana status permohonan kendaraan saya?" |
| Stok di tangan | `stock_on_hand` | `stock_monitor` | "Berapa stok produk ini di cabang saya?" |
| Ringkasan umur piutang | `ar_aging_summary` | `aging_dashboard` | "Berapa total piutang yang sudah lewat jatuh tempo?" |
| Ringkasan umur utang | `ap_aging_summary` | `aging_dashboard` | "Berapa total utang yang sudah lewat jatuh tempo?" |
| Pencarian aset | `asset_lookup` | `asset` | "Di cabang mana dan apa status aset dengan kode ini?" |
| Status pesanan pembelian | `purchase_order_status` | `purchase_order` | "Bagaimana status PO nomor ini?" |
| Saldo piutang pelanggan | `customer_outstanding` | `ar_outstanding_report` | "Berapa sisa tagihan pelanggan ini?" |
| Saldo utang pemasok | `supplier_outstanding` | `ap_outstanding_report` | "Berapa utang ke pemasok ini?" |
| Status pesanan penjualan | `sales_order_status` | `sales_order` | "Bagaimana status pesanan penjualan nomor ini?" |
| Ringkasan kepatuhan pajak | `tax_compliance_summary` | `tax_report` | "Berapa total DPP dan PPN faktur pajak masa pajak ini?" |
| Ringkasan pipeline CRM | `crm_pipeline_summary` | `crm_opportunity` | "Berapa nilai peluang penjualan per tahap?" |
| Proyeksi arus kas | `cash_flow_forecast` | `cash_flow_forecast_report` | "Bagaimana proyeksi arus kas 90 hari ke depan?" |
| Ringkasan penggajian | `payroll_summary` | `hr_payroll` | "Berapa total gaji bersih payroll run bulan ini?" |
| Profitabilitas proyek | `project_profitability` | `project_profitability_report` | "Bagaimana ringkasan profitabilitas proyek aktif?" |
| Ringkasan langganan (MRR/ARR) | `subscription_mrr_summary` | `subscription` | "Berapa MRR langganan saat ini?" |
| Ringkasan manufaktur dan MRP | `manufacturing_summary` | Salah satu dari `bom`, `production_order`, `mrp_run` | "Berapa perintah produksi yang sedang berjalan?" |
| Kesiapan penutupan periode akhir bulan | `month_end_close_readiness` | Salah satu dari `period_closing`, `journal_entry`, `business_health_check.view` | "Apa saja penghalang penutupan periode akhir bulan ini?" |
| Ringkasan konsolidasi grup | `consolidation_summary` | `view_all_companies` dan `consolidation_report` | "Bagaimana ringkasan konsolidasi grup?" |
| Ringkasan Business Health Check | `business_health_summary` | `business_health_check.view` (laporan seluruh perusahaan hanya untuk pengguna yang dapat melihat semua cabang) | "Bagaimana skor kesehatan bisnis saat ini?" |

### Alat pembuat draf

| Alat | Nama teknis | Izin yang dibutuhkan | Contoh permintaan |
|---|---|---|---|
| Draf permohonan kendaraan dinas | `draft_vehicle_loan` | `vehicle_loan.request` | "Buatkan draf permohonan kendaraan untuk besok." |
| Draf permintaan pembelian | `draft_purchase_request` | `purchase_request.create` | "Buatkan draf permintaan pembelian untuk produk ini." |
| Draf penawaran penjualan | `draft_sales_quotation` | `sales_quotation.create` | "Buatkan draf penawaran penjualan untuk pelanggan ini." |
| Draf pesanan penjualan | `draft_sales_order` | `sales_order.create` | "Buatkan draf pesanan penjualan untuk pelanggan ini." |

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

Kuota dihitung dari jumlah token masukan dan keluaran per pengguna per hari, dengan
bawaan **500.000** token/hari untuk instalasi baru atau instalasi yang nilai bawaannya
belum pernah diubah admin (`0` berarti tanpa batas). Bila kuota habis, Anda mendapat
pesan kuota habis dan dapat meminta admin menaikkannya di **Pengaturan**. Asisten juga
mengenali halaman aplikasi yang sedang Anda buka sebagai konteks tambahan untuk memilih
alat yang relevan.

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
