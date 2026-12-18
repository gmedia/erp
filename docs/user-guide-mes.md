# Panduan: Shop-Floor Tablet MES

## Gambaran Umum

Halaman **Shop-Floor MES** (`/mes`) adalah antarmuka tablet lantai produksi untuk operator
work center. Semua aksi utama dirancang 1-tap dengan target sentuh minimal 56px sehingga
operator dapat memulai operasi, menjeda, mencatat hasil WIP, mencatat scrap, memindai lot
material GS1-128, dan menyelesaikan perintah produksi tanpa berpindah halaman.

Halaman membaca antrean perintah produksi berstatus `released` dan `in_progress`, sesi
operator aktif atau dijeda, serta daftar work center aktif melalui `GET /api/mes`. Seluruh
data dibatasi oleh perusahaan aktif dan cabang operator; data perusahaan atau cabang lain
tidak ditampilkan dan ditolak sebagai `404` oleh API.

## Menu & Navigasi

| Menu | URL | Fungsi |
|------|-----|--------|
| Shop-Floor MES | `/mes` | Antrean perintah produksi, stasiun operator 1-tap, pindai GS1-128, dan log event |

Menu memerlukan izin `mes`. Aksi mencatat event memerlukan `mes.operate`, sedangkan
penyelesaian perintah produksi memerlukan `mes.complete`. Izin `mes.manage` tersedia
untuk pengelolaan konfigurasi modul. Jika menu tidak terlihat, minta administrator
memberikan izin yang sesuai melalui halaman Izin Akses.

## Antrean Perintah Produksi dan Stasiun Operator

1. Buka **Shop-Floor MES** (`/mes`).
2. Pilih **Work Center** pada filter di kartu **Work Order Queue** untuk membatasi antrean
   dan sesi pada pusat kerja tertentu, atau biarkan **All work centers**.
3. Gunakan tab filter antrean **All**, **Released**, atau **In Progress** untuk menyaring
   status perintah produksi.
4. Pilih salah satu perintah pada tabel (desktop/tablet) atau kartu (ponsel) dengan
   menekan **Select**. Perintah terpilih tampil di kartu **Operator Station** beserta
   kuantitas, jumlah selesai, dan jumlah scrap.
5. Stasiun operator menampilkan sesi aktif atau dijeda untuk perintah tersebut. Jika belum
   ada sesi, tekan **Start** untuk memulai operasi pada work center terpilih.

Semua tombol aksi operator (`Start`, `Pause`, `Resume`, `+ Good Output`, `+ Scrap`,
`Complete Operation`, dan `Finalize Work Order`) memakai tinggi minimum 56px agar nyaman
ditekan saat operator memakai sarung tangan.

## Operasi 1-Tap

| Tombol | Event API | Efek |
|--------|-----------|------|
| **Start** | `start` | Membuat sesi kerja aktif untuk perintah dan work center terpilih |
| **Pause** | `pause` | Mengakumulasi waktu aktif lalu menjeda sesi |
| **Resume** | `resume` | Melanjutkan sesi yang dijeda |
| **+ Good Output** | `record_output` | Menambah kuantitas hasil baik WIP pada sesi aktif |
| **+ Scrap** | `record_scrap` | Menambah kuantitas scrap beserta kode alasan pada sesi aktif |
| **Scan Material** | `scan_material` | Memvalidasi barcode GS1-128 dan mencocokkan lot bahan baku order |
| **Complete Operation** | `complete_order` | Menutup sesi terbuka dan menyelesaikan perintah produksi |
| **Finalize Work Order** | `POST /api/mes/orders/{order.ulid}/complete` | Finalisasi perintah produksi beserta posting hasil dan jurnal |

Pencatatan output dan scrap hanya menambah akumulasi kuantitas WIP pada sesi; stok dan
jurnal baru diposting sekali ketika perintah produksi diselesaikan.

## Memindai Barcode GS1-128

1. Pada kartu **GS1-128 Material Scan**, pindai atau tempel payload GS1-128 ke kolom
   **GS1-128 Barcode**. Parser berjalan langsung di perangkat dan menampilkan pratinjau
   **GTIN-14 (01)**, **Lot (10)**, **Expiry (17)**, dan **Quantity (30)**.
2. Payload yang valid ditandai **GS1-128 valid**. Contoh payload netral:
   `(01)08991234567891(17)270200(10)LOT-26A(30)5`.
3. Tekan **Scan Material** (atau tombol Enter). Frontend mengirim `scanned_gs1_raw` pada
   payload event ke `POST /api/mes/events` dengan `event_type: "scan_material"`.
4. Server memvalidasi AI `(10)` dan mencocokkan nomor lot dengan lot bahan baku milik
   perintah produksi. Lot yang tidak cocok atau barcode tidak valid ditolak dengan kode
   `mes.invalid_gs1_lot`.
5. Barcode yang masih terpasang ditandai **Attached to next event** dan ikut dilampirkan
   pada event output atau scrap berikutnya. Tekan **Clear scan** untuk melepasnya.

Jika AI `(30)` kuantitas tersedia, nilai tersebut otomatis menjadi usulan awal pada dialog
**+ Good Output**.

## Mencatat Output WIP dan Scrap

1. Saat sesi berstatus **Active**, tekan **+ Good Output** atau **+ Scrap**.
2. Isi **Quantity** lebih dari nol. Untuk scrap, isi juga **Scrap reason code** opsional
   (maksimal 48 karakter, misalnya `BURRS`).
3. Tekan **Record Output** atau **Record Scrap**. Event tercatat pada timeline **Recent
   Operation Events** dan total **Reported good** / **Reported scrap** pada stasiun
   operator diperbarui.
4. Untuk sesi **Paused**, tombol output dan scrap tidak ditampilkan sampai operator menekan
   **Resume**.

## Idempotensi dan Percobaan Ulang (`client_event_uuid`)

Setiap aksi membuat `client_event_uuid` baru melalui `crypto.randomUUID()` dan mengirimkannya
ke API MES. Server menyimpan pasangan unik `(company_id, client_event_uuid)` beserta hash
payload kanonik:

- Pengiriman ulang payload identik dengan `client_event_uuid` yang sama dibalas `200`
  (`replayed: true`) tanpa menggandakan kuantitas, stok, atau jurnal.
- Penggunaan `client_event_uuid` yang sama dengan payload berbeda ditolak `409` dengan kode
  `mes.idempotency_payload_conflict`.

Jika perangkat kehilangan koneksi atau server membalas galat sementara (`5xx`/`429`), halaman
menampilkan banner **Event waiting for retry** dan menyimpan event tertunda di
`localStorage`. Menekan **Retry** mengirim ulang payload dan `client_event_uuid` yang sama
sehingga server dapat melakukan deduplikasi dengan aman. Menekan **Discard** membuang event
tertunda tanpa mengirim apa pun.

## Menyelesaikan Work Order

1. Pastikan perintah produksi berstatus **In Progress** dan operator memiliki izin
   `mes.complete`.
2. Tekan **Complete Operation** atau **Finalize Work Order**, lalu konfirmasi pada dialog.
3. Backend menutup seluruh sesi terbuka untuk order tersebut, mengakumulasi waktu aktif
   menjadi biaya overhead MES, lalu mendelegasikan penyelesaian ke aksi penyelesaian
   perintah produksi satu kali.
4. Untuk perintah berstatus **Released**, tombol penyelesaian dinonaktifkan sampai status
   perintah menjadi **In Progress**.
5. Order yang sudah selesai hilang dari antrean dan tidak dapat diproses ulang; replay
   dengan `client_event_uuid` yang sama tetap mengembalikan `200` tanpa posting ganda.

## Verifikasi dan Pemecahan Masalah

- **Menu tidak muncul atau API membalas `403`**: pastikan karyawan memiliki izin `mes`
  (serta `mes.operate` / `mes.complete` sesuai aksi).
- **Antrean kosong**: pastikan terdapat perintah produksi berstatus `released` atau
  `in_progress` pada cabang operator di perusahaan aktif.
- **Pindai material gagal (`mes.invalid_gs1_lot`)**: periksa check digit GTIN, AI `(10)`,
  dan pastikan nomor lot terdaftar untuk bahan baku perintah produksi pada cabang yang sama.
- **Penyelesaian gagal (`mes.invalid_operation_state`)**: pastikan perintah sudah berstatus
  `in_progress` dan work center terpilih aktif pada cabang order.
- **Contoh domain on-premise**: gunakan data perusahaan Anda sendiri, misalnya
  `perusahaan.contoh`; tidak ada nama perusahaan, domain, atau logo yang di-hardcode pada
  halaman maupun panduan ini.
