# Panduan: Pemindai RF WMS dan Outbox Offline

## Gambaran Umum

Halaman **RF Scanner** (`/wms/rf-scanner`) dipakai operator gudang untuk memindai barcode
GS1-128 maupun barcode standar, mengantrekan operasi WMS saat perangkat sedang offline,
mengirim ulang antrean ke server, menyelesaikan konflik stok, dan mencetak label ZPL II.
Parser GS1-128 berjalan sepenuhnya di perangkat sehingga hasil uraian tetap tampil tanpa
koneksi.

Operasi yang didukung adalah `pick`, `putaway`, `bin_transfer`, dan `cycle_count`. Setiap
operasi di outbox memiliki `client_operation_id` unik (ULID) yang membuat pengiriman ulang
bersifat idempoten di server.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| RF Scanner | `/wms/rf-scanner` | Pindai barcode, kelola outbox offline, selesaikan konflik stok, dan cetak label ZPL |

Hak akses mengikuti permission WMS yang sudah ada, antara lain `warehouse_pick_wave`,
`warehouse_pick_wave.confirm_pick`, `warehouse_location`, `warehouse_putaway_rule`,
`goods_receipt`, `product_lot`, atau `stock_monitor`. Jika menu tidak terlihat, minta
administrator memberikan izin yang sesuai.

---

## Memindai dan Mengantrekan Operasi Offline

1. Buka **Inventory → RF Scanner** (`/wms/rf-scanner`).
2. Pindai atau ketik barcode pada kolom **Barcode**. Payload GS1-128 langsung diuraikan
   secara lokal dan menampilkan **GTIN-14**, **Lot (10)**, **Expiry (17)**, **Serial (21)**,
   dan **Quantity (30)**; barcode biasa ditandai sebagai **Standard barcode**.
3. Pilih **Operation** (`pick`, `putaway`, `bin_transfer`, atau `cycle_count`), lalu pilih
   gudang, bin, produk, dan lot (bila produk berlot). Untuk `bin_transfer`, pilih juga bin
   tujuan dan lot tujuan bila berbeda.
4. Isi **Quantity** lalu tekan **Add to Outbox**. Operasi tersimpan di localStorage dengan
   `client_operation_id` unik sehingga tetap aman saat halaman dimuat ulang atau perangkat
   kehilangan koneksi.
5. Saat koneksi tersedia, tekan **Sync Outbox**. Setiap operasi dikirim berurutan ke
   `POST /api/wms/offline-scans`; hasil sukses dihapus dari antrean, sedangkan kegagalan
   ditandai pada entri terkait. Operasi yang gagal validasi dapat dicoba lagi atau dihapus.

---

## Menyelesaikan Konflik Stok (409)

Jika stok fisik tidak mencukupi, server membalas `409` dengan kode stabil
`wms.offline_stock_conflict`. Dialog **Resolve Stock Conflict** terbuka otomatis dan
menampilkan:

- **Requested qty**, **Available qty**, dan **Shortfall qty** (rata kanan, `tabular-nums`).
- Daftar `alternate_bins_lots` berurutan FEFO (tanggal kedaluwarsa paling dekat lebih dulu)
  beserta kode bin, nomor lot, tanggal kedaluwarsa, dan stok tersedia tanpa reservasi.

Pilihan resolusi:

| Aksi | `resolution_strategy` | Efek |
|------|-----------------------|------|
| **Use Alternate Bin/Lot** | `use_alternate` | Membuat operasi baru dengan `supersedes_operation_id` dan bin/lot alternatif terpilih |
| **Partial Pick Available Qty** | `partial_pick` | Mengambil stok tersedia untuk operasi `pick` lalu mencatat kekurangan pada tugas picking |
| **Remove from Outbox** | — | Menghapus operasi konflik dari outbox tanpa mengirim apa pun |

Resolusi yang dipilih diantrekan sebagai operasi baru dengan `client_operation_id` baru dan
dikirim ulang ke `POST /api/wms/offline-scans` saat perangkat online.

---

## Mencetak Label ZPL

1. Pilih **Label type** (bin atau lot) dan target bin/lot pada kartu **ZPL Label Print**.
2. Tekan **Preview & Print ZPL**. Dialog menampilkan pratinjau ZPL II yang sudah disanitasi
   dari `WmsLabelController` dalam font monospace.
3. Pilih format label **4x2 in** atau **4x6 in**, lalu tekan **Copy ZPL** untuk menyalin ke
   clipboard atau **Download .zpl** untuk mengunduh berkas label siap kirim ke antrean printer.

Data dinamis pada label (nama produk, lot, kode bin) disanitasi server sehingga karakter
perintah ZPL berbahaya tidak dapat disisipkan.
