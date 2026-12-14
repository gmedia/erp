# Changelog

Semua perubahan penting pada produk ERP ini dicatat di berkas ini. Format mengikuti
[Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/) dan penomoran
[Semantic Versioning](https://semver.org/lang/id/). Status implementasi aktual per modul:
[docs/database/IMPLEMENTATION_STATUS.md](./docs/database/IMPLEMENTATION_STATUS.md).

## [Unreleased]

### Track 6D — HRM Talent & Absensi Biometrik (dirilis di `v1.10.0`)

Semua `8/8` PR 6D sudah ter-merge dan masuk rilis [1.10.0](#1100---2026-12-14). Rincian lingkup:
[docs/roadmap/v1.9-v2.0-roadmap.md](./docs/roadmap/v1.9-v2.0-roadmap.md) §4.4.

- Lihat bagian *Added* `## [1.10.0]` untuk daftar PR. Tidak ada item 6D yang tersisa di `[Unreleased]`.

## [2.0.0] - 2026-12-14

Rilis `v2.0.0` menutup **Track 6A — Custom Fields, Form Extensibility & Ad-Hoc Pivot BI** (`T6A-PR1..PR9` ter-merge;
`PR10` hardening, seeder demo, panduan, dan E2E masih *in flight* di issue [#1422](https://github.com/gmedia/erp/issues/1422)).
Seluruh migrasi bersifat **aditif**: tabel baru `custom_field_definitions`, `custom_field_values`, dan
`pivot_report_definitions` beserta izinnya; tidak ada tabel yang di-drop dan tidak ada kolom eksisting yang diubah.
Panduan upgrade: [docs/upgrade/v1.10-to-v2.0.md](./docs/upgrade/v1.10-to-v2.0.md). Issue rilis: [#1438](https://github.com/gmedia/erp/issues/1438).

**Keputusan pemilik `2026-12-14` — iOS tetap ditunda.** Target iOS Track `5C-2` (`T5C2-PR4`, `PR5`, `PR6`) tidak termasuk
`v2.0.0`. Repositori belum memiliki direktori `ios/`. Lihat *Ditunda eksplisit*.

### Added

#### Track 6A — Custom Fields & Pivot BI (`T6A-PR1..PR9` ter-merge, `PR10` in flight)

- **Definisi custom field bertipe** (`T6A-PR1` [#1424](https://github.com/gmedia/erp/pull/1424), issue
  [#1413](https://github.com/gmedia/erp/issues/1413)): tabel `custom_field_definitions` per perusahaan dan entitas
  whitelist (`customers`, `suppliers`, `products`, `employees`, `assets`, `goods_receipts`, `delivery_orders`,
  `purchase_orders`, `sales_orders`). Tidak ada tabel dinamis buatan pengguna.
- **Penyimpanan nilai bertipe** (`T6A-PR2` [#1427](https://github.com/gmedia/erp/pull/1427), issue
  [#1414](https://github.com/gmedia/erp/issues/1414)): `custom_field_values` dengan kolom bertipe terpisah
  (teks, angka `decimal(18,6)`, tanggal, boolean, JSON terbatas).
- **API dan validasi definisi serta nilai** (`T6A-PR3` [#1430](https://github.com/gmedia/erp/pull/1430), issue
  [#1415](https://github.com/gmedia/erp/issues/1415)): `routes/api/custom-fields.php`.
- **Integrasi FormRequest dan casting bertipe** (`T6A-PR4` [#1434](https://github.com/gmedia/erp/pull/1434), issue
  [#1416](https://github.com/gmedia/erp/issues/1416)): entitas `Customer`, `Supplier`, `Product`, `Employee`, `Asset`.
- **UI `/settings/custom-fields`** (`T6A-PR5` [#1433](https://github.com/gmedia/erp/pull/1433), issue
  [#1417](https://github.com/gmedia/erp/issues/1417)): daftar, buat, ubah, dan hapus definisi dengan komponen shadcn.
- **Form, daftar, dan filter yang dapat diperluas** (`T6A-PR6` [#1436](https://github.com/gmedia/erp/pull/1436), issue
  [#1418](https://github.com/gmedia/erp/issues/1418)): bidang custom tampil di form, kolom daftar, dan filter entitas.
- **Ekspor dan impor Excel** untuk definisi dan nilai custom field (`T6A-PR7` [#1437](https://github.com/gmedia/erp/pull/1437),
  issue [#1419](https://github.com/gmedia/erp/issues/1419)).
- **Backend pivot BI ad-hoc** (`T6A-PR8` [#1426](https://github.com/gmedia/erp/pull/1426), issue
  [#1420](https://github.com/gmedia/erp/issues/1420)): dataset whitelisted (`sales_orders`, `purchase_orders`,
  `stock_movements`, `journal_entries`), batas dimensi dan metrik, serta `routes/api/pivot-bi.php`.
- **UI `/reports/pivot-builder` dan ekspor Excel** (`T6A-PR9` [#1431](https://github.com/gmedia/erp/pull/1431), issue
  [#1421](https://github.com/gmedia/erp/issues/1421)).
- **Hardening, seeder demo realistis, panduan, dan E2E** (`T6A-PR10`, issue [#1422](https://github.com/gmedia/erp/issues/1422)):
  **belum ter-merge** pada saat rilis ini ditulis. Panduan
  `docs/user-guide-custom-fields-pivot.md` (dibuat oleh PR10, belum ada di `main`) akan dikirim bersama PR10.

### Changed

- Menu **Custom Fields** (`settings/custom-fields`) dan **Pivot Builder** (`reports/pivot-builder`) didaftarkan di `MenuSeeder`.

## [1.10.0] - 2026-12-14

Rilis `v1.10.0` adalah rilis interim sebelum Track 6A dan `v2.0.0`. Isinya menutup **Track 6D — HRM Talent & Absensi
Biometrik** (PR1–PR8), **Track 5C-2 PR3** (indikator status sinkronisasi offline Android), perbaikan keamanan
payload biometrik, penyegaran dokumentasi, serta perbaikan gerbang CI cepat. Seluruh migrasi tetap **aditif**:
primary key `bigint`, foreign key, impor/ekspor, dan kontrak API lama tidak berubah. Panduan upgrade:
[docs/upgrade/v1.9-to-v1.10.md](./docs/upgrade/v1.9-to-v1.10.md). Issue rilis: [#1412](https://github.com/gmedia/erp/issues/1412).

**Keputusan pemilik `2026-12-14` — iOS ditunda.** Target iOS Track `5C-2` (`T5C2-PR4`, `PR5`, `PR6`) tetap di backlog
dan **tidak** termasuk `v1.10.0`. Repositori belum memiliki direktori `ios/`. Lihat *Ditunda eksplisit*.

**Track 6A dalam pengerjaan.** Custom field dan pivot BI masuk ke rilis `v2.0.0`, bukan `v1.10.0`. Status per `2026-12-14`
tercatat di bagian *Track 6A* di bawah.

### Added

#### Track 6D — HRM Talent & Absensi Biometrik (`T6D-PR1..8`, `8/8` PR)

- **Recruitment / ATS** (`T6D-PR1` [#1399](https://github.com/gmedia/erp/pull/1399), `T6D-PR2` [#1400](https://github.com/gmedia/erp/pull/1400)):
  lowongan, pelamar, tahap seleksi di atas mesin `Pipeline`, konversi pelamar menjadi `Employee`, serta UI shadcn
  untuk daftar lowongan, pelamar, dan papan pipeline. Issue: [#1391](https://github.com/gmedia/erp/issues/1391),
  [#1392](https://github.com/gmedia/erp/issues/1392).
- **KPI & performance appraisal** (`T6D-PR3` [#1401](https://github.com/gmedia/erp/pull/1401), `T6D-PR4`
  [#1407](https://github.com/gmedia/erp/pull/1407)): siklus penilaian, indikator KPI dengan bobot, skor pegawai, dan
  kalibrasi oleh atasan. Issue: [#1393](https://github.com/gmedia/erp/issues/1393), [#1394](https://github.com/gmedia/erp/issues/1394).
- **Shift scheduling kompleks** (`T6D-PR5` [#1402](https://github.com/gmedia/erp/pull/1402), `T6D-PR6`
  [#1404](https://github.com/gmedia/erp/pull/1404)): pola rotasi, pertukaran shift dengan persetujuan, lembur otomatis
  di atas `WorkShift`, `AttendanceRecord`, dan `OvertimeRequest`, serta UI perencana rotasi. Issue:
  [#1395](https://github.com/gmedia/erp/issues/1395), [#1396](https://github.com/gmedia/erp/issues/1396).
- **Konektor absensi biometrik** (`T6D-PR7` [#1403](https://github.com/gmedia/erp/pull/1403)): penerimaan log kehadiran
  lewat protokol push, idempoten ke `AttendanceRecord`. **Template biometrik tidak disimpan** di ERP; hanya ID pegawai
  dan cap waktu. Issue: [#1397](https://github.com/gmedia/erp/issues/1397).
- **Demo seeder, panduan pengguna, uji keamanan tenant, dan E2E 6D** (`T6D-PR8`
  [#1411](https://github.com/gmedia/erp/pull/1411)): `DemoAdvancedHrmSeeder` (idempoten, hanya staging/demo), panduan
  [docs/user-guide-hrm-talent.md](./docs/user-guide-hrm-talent.md), dan E2E `tests/e2e/hrm/`. Issue:
  [#1398](https://github.com/gmedia/erp/issues/1398).

#### Track 5C-2 — Android offline sync status (`T5C2-PR3`)

- Indikator status sinkronisasi offline Android (`SyncStatusIndicator`) dan integritas antrean di atas inti offline:
  pending, sedang sinkron, gagal, dan konflik. Tujuannya menjaga *zero data loss* dan memberi tahu pengguna saat ada
  antrean yang belum terkirim. PR [#1410](https://github.com/gmedia/erp/pull/1410), issue
  [#1370](https://github.com/gmedia/erp/issues/1370).
- Android saja. iOS ditunda (lihat *Ditunda eksplisit*).

#### Track 6A — Custom Fields & Pivot BI (sebagian; masuk pasca-`v1.10.0`)

- `T6A-PR1` definisi custom field bertipe ([#1424](https://github.com/gmedia/erp/pull/1424), issue
  [#1413](https://github.com/gmedia/erp/issues/1413)).
- `T6A-PR2` penyimpanan nilai bertipe ([#1427](https://github.com/gmedia/erp/pull/1427), issue
  [#1414](https://github.com/gmedia/erp/issues/1414)).
- `T6A-PR3` API dan validasi definisi serta nilai ([#1430](https://github.com/gmedia/erp/pull/1430), issue
  [#1415](https://github.com/gmedia/erp/issues/1415)).
- `T6A-PR8` backend pivot BI ad-hoc ([#1426](https://github.com/gmedia/erp/pull/1426), issue
  [#1420](https://github.com/gmedia/erp/issues/1420)).

### Changed

- **Penyegaran dokumentasi pascarilis** (`docs: refresh post-v1.9.0 status`, [#1409](https://github.com/gmedia/erp/pull/1409),
  issue [#1408](https://github.com/gmedia/erp/issues/1408)): module registry dan panduan HRM diselaraskan dengan
  status merge terbaru.
- **Gerbang CI cepat** (`ci: speed up PR gates`, [#1425](https://github.com/gmedia/erp/pull/1425), issue
  [#1423](https://github.com/gmedia/erp/issues/1423)): pemetaan *affected* per modul dan lewati shard Pest yang idle.
  Tidak mengubah cakupan uji yang wajib lulus.
- **Perbaikan audit pemetaan affected** (`ci: fix affected-mapper audit findings`, [#1429](https://github.com/gmedia/erp/pull/1429),
  issue [#1428](https://github.com/gmedia/erp/issues/1428)): perbaikan temuan audit dan fallback mode kosong.

### Fixed

- Tidak ada perbaikan bug fungsional terpisah pada rilis ini di luar item keamanan di bawah.

### Security

- **Whitelist payload biometrik** (`fix(security)`, [#1406](https://github.com/gmedia/erp/pull/1406), issue
  [#1405](https://github.com/gmedia/erp/issues/1405)): hanya kunci di whitelist yang disimpan sebagai `raw_payload`
  (kunci lain dibuang); body dibatasi `4096` byte dan melebihi batas dijawab `422 biometric.payload_too_large`.
  Template biometrik tidak pernah disimpan.

### Ditunda eksplisit (dicatat untuk v1.10.0)

- **Track 5C-2 — iOS (`T5C2-PR4` target iOS, `T5C2-PR5` `device_tokens` iOS + push, `T5C2-PR6` build per perusahaan iOS).**
  Keputusan pemilik `2026-12-14`: iOS ditunda. Repositori belum memiliki direktori `ios/`.
- **Track 6A — Custom Fields & Pivot BI (`v2.0.0`).** Sisa yang belum ter-merge: `T6A-PR9` pivot BI UI dan ekspor Excel
  (PR [#1431](https://github.com/gmedia/erp/pull/1431) terbuka, issue [#1421](https://github.com/gmedia/erp/issues/1421)),
  `T6A-PR4` integrasi FormRequest ([#1416](https://github.com/gmedia/erp/issues/1416)), `T6A-PR5` UI definisi
  ([#1417](https://github.com/gmedia/erp/issues/1417)), `T6A-PR6` form/daftar/filter
  ([#1418](https://github.com/gmedia/erp/issues/1418)), `T6A-PR7` ekspor/impor
  ([#1419](https://github.com/gmedia/erp/issues/1419)), dan `T6A-PR10` hardening, seeder demo, panduan, serta E2E
  ([#1422](https://github.com/gmedia/erp/issues/1422)). Semua masih berstatus issue terbuka tanpa PR, kecuali PR9.
- **Track 6C — POS ritel:** progres, belum selesai (lihat rilis `v1.9.0`).

## [1.9.0] - 2026-12-13

Rilis `v1.9.0` menutup Track 5A (ULID), Track 5B sebagian (portal, payment gateway, bank H2H, auto-match,
PJAP, hardening), Track 5C-1 (WMS), Track 5D (HA/operasional, read replica dan bucket isolation), Track 6B (manufaktur lanjutan), dan
Track 6C (POS, progres). Seluruh migrasi tetap **aditif**: primary key `bigint`, foreign key, impor/ekspor, dan
kontrak API lama tidak berubah. Panduan upgrade: [docs/upgrade/v1.8-to-v1.9.md](./docs/upgrade/v1.8-to-v1.9.md).

**Keputusan pemilik `2026-12-13` — Track 5C-2 Android-first:** iOS ditunda. `T5C2-PR4` (target iOS), `PR5`
(`device_tokens` iOS + push), dan `PR6` (build per perusahaan iOS) dipindahkan ke backlog pasca-`v1.9.0`.
Lingkup Android di `v1.9.0`: `T5C2-PR1` dan `PR2`; `PR3` dan `PR7` ditunda ke pasca-`v1.9.0`.
Lihat bagian *Added* (Track 5C-2) dan *Ditunda eksplisit*.

### Added

#### Track 5A — Migrasi URL publik ULID (52 model legacy)

- `T5A-PR1..12` (`12/12` slot blueprint dalam `15` PR; #1197, #1221, #1233, #1235, #1237, #1239, #1240, #1243,
  #1245, #1247, #1266, #1279, #1280, #1298, #1306). Wave 1 dipecah 4 PR (#1221, #1233, #1235, #1237), Wave 4
  dipecah 3 PR (#1279, #1280, #1298), dan PR fix uji #1266.
- Seluruh 52 model legacy ber-route API memakai `ulid` sebagai route key. `All52LegacyModelsPublicUlidAuditTest`
  menjaga agar tidak ada `${id}` pada path URL.
- Model ber-`HasPublicUlid` naik dari `73` menjadi `157` (berkas model, tidak termasuk trait).
- Audit dan catatan backfill on-premise: `T5A-PR12` (#1286, PR #1306).
- Fallback numerik tetap aktif secara bawaan (`ULID_NUMERIC_ROUTE_FALLBACK=true`) sampai APK mobile ber-ULID
  terpasang.

#### Track 5B — Portal, payment gateway, bank H2H (opsional, nonaktif secara bawaan)

- **Portal pelanggan & vendor** (`T5B-PR1` #1297, `T5B-PR2` #1293/#1328, `T5B-PR3` #1294/#1341, `T5B-PR4`
  #1295/#1329, `T5B-PR5` #1308, `T5B-PR12` #1326): identitas portal terpisah dari `User` internal dengan guard
  Sanctum tersendiri; setiap kueri dikunci ke `company_id` dan pihak. Vendor mengunggah tagihan lewat chunk upload.
- **Payment gateway** (`T5B-PG-PR1..7`, `7/7` PR; #1195/#1199, #1202/#1204, #1206/#1207, #1208/#1209,
  #1210/#1218, #1212/#1213, #1223/#1228): adapter Xendit dan Duitku (`is_active = false` bawaan), VA/QRIS,
  webhook bertanda tangan dan idempoten, serta MDR `52210` melalui kliring dua-tahap `11130`.
- **Bank H2H & auto-match**: batch ekspor instruksi pembayaran AP dengan maker-checker dan checksum SHA-256
  (`T5B-PR10` #1313); impor statement bank ke `BankReconciliation` dengan baris idempoten (`T5B-PR8` #1312); aturan
  auto-match data-driven dengan toleransi BCMath dan alur tinjau (`T5B-PR9` #1301/#1314).
- **PJAP / CoreTax API** (`T5B-PR11` #1316): adapter opsional; gerbang peninjauan konsultan pajak (U6) tetap
  berlaku dan ekspor on-premise tetap jalur utama.
- **Hardening** (`T5B-PR12` #1326): uji lintas-tenant, SoD, dan rate-limit pada endpoint portal.

#### Business Health Check (pascabiruprint)

- `BHC-PR1..7` (`7/7` cakupan dalam `6` PR; #1198, #1205, #1214, #1220, #1226, #1230): 6 dimensi, 24 indikator,
  profil industri, rekomendasi prioritas, dan ekspor PDF direksi. Dompdf dikunci `isRemoteEnabled=false`,
  `isPhpEnabled=false`, dan `chroot=base_path('public')`.

#### Track 5C-1 — WMS bin/rack/zone, putaway, wave & batch picking

- `T5C1-PR1..7` (`7/7` PR; #1315, #1310/#1338, #1311/#1352, #1317/#1340, #1318/#1351, #1319/#1355,
  #1320/#1356): hierarki `WarehouseZone` / `WarehouseRack` / `WarehouseBin`, aturan directed putaway data-driven
  dengan kapasitas dan afinitas lot, alokasi bin pada penerimaan dan pengeluaran (FIFO/FEFO), wave picking,
  batch picking dengan pick-list tercetak, UI lokasi dan pemindai mobile, serta laporan okupansi bin.

#### Track 5D — HA, read replica, bucket isolation, ISO 27001 & DR

- Isolasi bucket MinIO publik/privat (`T5D-PR3` #1201) dan cutover aset merek (#1216).
- Replika baca MariaDB opsional dengan sticky session (`T5D-PR2` #1287).
- Blueprint HA multi-node Octane Swoole dan uji isolasi stateless (#1281/#1288, #1283/#1289).
- Pemetaan kontrol ISO/IEC 27001:2022 dan guard retensi `10` tahun (UU KUP) (#1284/#1290).
- Runbook DR teruji dan verifikasi kesiapan DR (#1285/#1291).

#### Track 5C-2 — Android offline-first (status per `2026-12-13`)

- **Lingkup `v1.9.0` = Android-first.** Keputusan pemilik `2026-12-13`; iOS ditunda (lihat *Ditunda eksplisit*).
- `T5C2-PR1` antrean sinkronisasi offline Android (penyimpanan lokal terenkripsi, ID idempotensi klien, resolusi
  konflik berbasis versi): PR [#1379](https://github.com/gmedia/erp/pull/1379) untuk issue
  [#1368](https://github.com/gmedia/erp/issues/1368). **Status: PR terbuka, belum di-merge pada saat penulisan.**
- `T5C2-PR2` cakupan awal offline Android (stocktake, penerimaan barang, kunjungan sales): PR
  [#1383](https://github.com/gmedia/erp/pull/1383) untuk issue [#1369](https://github.com/gmedia/erp/issues/1369).
  **Status: PR terbuka, belum di-merge pada saat penulisan.**

#### Track 6B — Manufaktur lanjutan (`T6B-PR1..9`, `9/9` PR)

- Pusat kerja dan routing BOM dengan biaya BCMath (`T6B-PR1` #1336); kapasitas dan perencanaan (CRP) (`T6B-PR2`
  #1333/#1357); inspeksi QC dan rencana inspeksi (`T6B-PR3` #1334/#1339); karantina lot dan gerbang rilis
  (`T6B-PR4` #1335/#1359); subkontrak dan pengeluaran bahan (`T6B-PR5` #1343/#1348); penerimaan barang jadi
  subkontrak dan konversi biaya GL (`T6B-PR6` #1344/#1360); mesin varians biaya standar vs aktual (`T6B-PR7`
  #1345/#1358); UI manufaktur lanjutan (`T6B-PR8` #1346/#1361); seeder demo, panduan, uji keamanan tenant, dan E2E
  (`T6B-PR9` #1347/#1363).

#### Track 6C — POS ritel native (progres; belum selesai)

- Backend `/api/pos/v1`, sesi terminal dan shift, order, pembayaran, refund dengan SoD, kas laci, 10 tabel POS,
  `pos_stock_variances` dengan kliring selisih stok `21160`, integrasi pajak Digunggung dan B2B CoreTax, serta
  layar back-office dan E2E (`T6C-POS-PR1..14`, `14/14` cakupan dalam `13` PR; #1249, #1251, #1253, #1254, #1257,
  #1258, #1264, #1267, #1269, #1272, #1273, #1274, #1275).
- Klien Flutter POS *white-label* dipelihara di repositori fork terpisah `gmedia/erp-pos-client`.

### Upgrade On-Premise: `v1.8.0` → `v1.9.0`

Ringkasan langkah (detail dan verifikasi: [docs/upgrade/v1.8-to-v1.9.md](./docs/upgrade/v1.8-to-v1.9.md)):

1. Backup database dan `.env` sebelum upgrade (`.env` disimpan di luar repositori).
2. `php artisan migrate --force`. Backfill ULID berjalan per chunk (`PublicUlidColumn::CHUNK_SIZE = 1000`), aman
   diulang bila terputus, dan tetap perlu maintenance window pada tabel besar (unique index dan `NOT NULL`).
3. `notifications.target_url` dimigrasikan otomatis dan idempoten oleh `NotificationTargetUrlUlidMigrator`.
4. Izin dan menu: `PermissionSeeder` dan `MenuSeeder` (keduanya idempoten). Demo seeder hanya untuk staging/demo.
5. Fallback numerik ULID tetap aktif (`ULID_NUMERIC_ROUTE_FALLBACK=true`). Pantau log
   `ulid.numeric_route_fallback`; matikan hanya setelah validasi di staging.
6. Modul opsional (payment gateway, portal, bank H2H, PJAP) nonaktif secara bawaan. Aktifkan setelah kredensial
   sandbox diuji dan rekonsiliasi akun `11130`/`52210` diverifikasi. Jangan jalankan `CoaSeeder` di produksi.

### Ditunda eksplisit (dicatat untuk v1.9.0)

Item berikut **tidak** termasuk `v1.9.0`. Setiap item dicatat sebagai sisa yang disengaja, sesuai Definition of
Done pada [roadmap §7](./docs/roadmap/v1.9-v2.0-roadmap.md).

- **Track 5C-2 — iOS (`T5C2-PR4` target iOS, `T5C2-PR5` `device_tokens` iOS + push, `T5C2-PR6` build per
  perusahaan iOS).** Keputusan pemilik `2026-12-13`: iOS ditunda; 5C-2 dilanjutkan dengan jalur **Android-first**.
  Repositori belum memiliki direktori `ios/`.
- **Track 5C-2 — Android `T5C2-PR3` indikator sinkronisasi ([#1370](https://github.com/gmedia/erp/issues/1370)) dan
  `T5C2-PR7` E2E mobile offline ([#1371](https://github.com/gmedia/erp/issues/1371)).** Ditunda ke pasca-`v1.9.0`
  (keputusan pemilik `2026-12-13`). Alasan: biaya CI rantai PR bertumpuk tinggi; fungsi inti sudah dikirim di
  `PR1`/`PR2`. Kedua issue tetap terbuka; PR yang sudah dibuka (#1385, #1388) tidak di-merge ke
  `v1.9.0` dan akan dikerjakan pada rilis lanjutan.
- Antrean offline POS (Track 6C) adalah implementasi terpisah dan tidak menggantikan 5C-2.
- **Track 5D — sisa operasional di luar repositori:** blueprint `T5D-PR1`, uji Octane multi-node `T5D-PR4`,
  pemetaan ISO `T5D-PR5`, dan runbook DR `T5D-PR6` sudah ter-merge (lihat *Added*). Yang tersisa adalah
  *pembuktian* di topologi produksi nyata klien, yang tidak dapat diverifikasi dari repositori.
- **Track 6A — Custom Fields, Form Extensibility & Ad-Hoc Pivot BI Builder:** menunggu persetujuan pemilik.
- **Track 6D — HRM Talent & Absensi Biometrik:** belum dimulai.
- **Track 6C — POS ritel:** progres, belum selesai (lihat bagian *Added*).

### Known Roadmap

- Issue #817 (**52 model legacy**) **selesai** pada Track 5A. Fallback numerik tetap aktif sampai APK mobile
  ber-ULID terpasang dan pemakaian `ulid.numeric_route_fallback` di log sudah nol.
- Sisa `v1.9.0` yang belum tertutup tercatat di bagian *Ditunda eksplisit*.

## [1.8.0] - 2026-12-09

Rilis penutup Fase 1–4 (`92/92` PR). Produk tetap **on-premise dan multi-perusahaan**: tidak ada
nama brand, domain, atau tenant yang di-hardcode; identitas perusahaan dibaca dari `Setting`,
`config('app.name')`, atau `.env`.

### Added

Kapabilitas enterprise Fase 1–4:

- **Multi-Company & Konsolidasi Keuangan**: master perusahaan, pergantian entitas aktif yang aman untuk
  Octane, `PeriodClosing`/saldo akun per perusahaan, mata uang fungsional, dan engine konsolidasi.
- **Transaksi Intercompany & Aturan Eliminasi**: pencatatan transaksi antarperusahaan dan eliminasi saat konsolidasi.
- **Subscription Billing & Deferred Revenue**: penagihan berulang, pengakuan pendapatan ditangguhkan, serta metrik MRR/ARR.
- **Manufaktur**: BOM berversi, Production Order, dan MRP.
- **Proyek/PSA**: WBS, timesheet, dan profitabilitas proyek.
- **Outbound Webhooks** (tanda tangan HMAC-SHA256 + penjaga SSRF) dan **API Key ber-scope** (`/api/external/v1`).
- **Pajak & CoreTax**: ekspor XML/CSV CoreTax, PPh 21/23/4(2), dan PPN.
- **Sales Order-to-Cash**: SO, DO, faktur, retur, dan credit note dengan penomoran dokumen.
- **Multi-Currency & Revaluasi FX**: kurs komersial (PSAK 10) dan kurs pajak (KMK) bertanggal efektif.
- **Treasury**: proyeksi arus kas, uang muka, klaim biaya, dan kas kecil.
- **WMS**: Lot/Serial dan Landed Cost.
- **HRM**: cuti, lembur, dan payroll.
- **CRM**, **Asisten AI** (tool terisolasi per perusahaan/cabang), dan **Unggah Berkas Chunk** lewat backend.
- **URL publik ULID**: seluruh entitas Fase 1.5–4 (74 model memakai `HasPublicUlid`) memakai `ulid` sebagai route key.

Data demo & rilis:

- Seeder demo realistis dan idempoten untuk seluruh stage workflow Fase 1–4.
- `ExchangeRateDemoSeeder`: Kantor Pusat (cabang pertama) kini juga memiliki kurs komersial dan KMK aktif
  (SGD, EUR, JPY) sehingga user non-admin di Kantor Pusat melihat kurs pada halaman Kurs Tukar.
- Versi aplikasi Android diselaraskan: `versionCode 8` dan `versionName "1.8.0"` pada `android/app/build.gradle`.
  Build per perusahaan tetap menimpa nilai ini lewat `MOBILE_VERSION_NAME`/`MOBILE_VERSION_CODE`
  (lihat [docs/mobile-multi-company-build.md](./docs/mobile-multi-company-build.md)).

### Security

Pengerasan `v1.8.0`:

- Penegakan scope multi-perusahaan dan cabang (`ResolvesBranchScope`, `EmployeeSalaryComponent`, controller Fase 1–3,
  dan 16 tool Asisten AI).
- Unggah chunk: allowlist ekstensi dan validator SVG ketat.
- Perbaikan XSS DOM pada cetak QR aset.
- Berkas ekspor CoreTax disimpan pada disk privat; password SMTP dimasking pada respons pengaturan.
- Pipeline: allowlist action, guard, dan field.
- Delegasi approval terisolasi; pemisahan tugas (SoD) pada Cuti/Lembur; pembatasan pembatalan di ESS.
- Asisten AI: penjaga SSRF dan pencegahan eksfiltrasi API key.
- Kolom tersembunyi 2FA Fortify dan penjaga ZIP-bomb pada impor XLSX.

### Performance

- Laravel Octane (Swoole): 6/6 shard E2E terverifikasi hijau.
- Penghapusan N+1 query pada Purchase Order, Journal Entry, Employee/Overtime, dan Sales Quotation.
- Optimasi test dengan trait `RefreshDatabaseSeededOnce` (seed sekali per proses).

### Upgrade On-Premise: v1.5.0 → v1.8.0

Seluruh migrasi bersifat aditif. Jalankan berurutan dan hentikan bila ada langkah yang gagal.
Prosedur backup dan rollback lengkap: [docs/roadmap/phase-1-rollout-and-operations.md](./docs/roadmap/phase-1-rollout-and-operations.md) §2.

1. **Backup** sebelum menyentuh apa pun: dump database MariaDB dan salinan `.env` (simpan di luar direktori aplikasi).
   ```bash
   mysqldump --single-transaction <db> > backup-pra-1.8.0.sql
   cp -p .env backup-pra-1.8.0.env
   ```
2. **Tarik kode/image rilis `v1.8.0`** (git tag atau pull image deploy), lalu pasang dependensi/aset sesuai
   [docs/deployment.md](./docs/deployment.md).
3. **Migrasi skema**:
   ```bash
   php artisan migrate --force
   ```
4. **Seeder master produksi** (hanya seeder master/statutori yang idempoten dan aman diulang; **jangan** menjalankan
   `db:seed` penuh atau `migrate:fresh` di produksi karena itu memuat data demo). `PermissionSeeder` wajib dijalankan
   **sebelum** `MenuSeeder` (sesuai `DatabaseSeeder`) agar menu baru Fase 1–4 tersinkronisasi dengan izinnya dan
   tidak terbuka ke pengguna tanpa izin. Jalankan hanya seeder untuk modul yang diaktifkan:
   ```bash
   php artisan db:seed --class=PermissionSeeder --force
   php artisan db:seed --class=MenuSeeder --force
   php artisan db:seed --class=CurrencySeeder --force
   php artisan db:seed --class=TaxRuleSeeder --force
   php artisan db:seed --class=CoretaxExportTemplateSeeder --force
   php artisan db:seed --class=LeaveTypeSeeder --force
   php artisan db:seed --class=OvertimeRateConfigSeeder --force
   php artisan db:seed --class=Pph21TerSeeder --force
   php artisan db:seed --class=BpjsRateSeeder --force
   php artisan db:seed --class=PayrollComponentSeeder --force
   php artisan db:seed --class=ExpenseCategorySeeder --force
   php artisan db:seed --class=CrmPipelineSeeder --force
   ```
   **Jangan menjalankan `CoaSeeder` di produksi**: seeder tersebut membuat tahun fiskal dan COA demo, memposting jurnal
   modal awal demo, dan menimpa setting akun. Akun GL baru Fase 1–4 dikonfigurasi administrator melalui
   **Pengaturan Admin > Akuntansi** (lihat
   [docs/upgrade-asset-disposal-journal.md](./docs/upgrade-asset-disposal-journal.md) dan
   [docs/upgrade-inventory-average-cost-in-transit.md](./docs/upgrade-inventory-average-cost-in-transit.md)).
5. **Bersihkan cache**: `php artisan optimize:clear` (lalu restart worker queue dan Octane agar memuat kode baru).
6. **Verifikasi**: `php artisan system-health:run` (wrapper terjadwal aplikasi yang juga mengirim notifikasi transisi status), lalu buka `/system-health` dan pastikan semua pemeriksaan hijau.
7. **Catatan penyimpanan berkas**:
   - Batch ekspor CoreTax menyimpan nama disk pada kolom `storage_disk`; unduhan selalu membaca disk milik batch,
     sehingga batch lama tetap terunduh. Bila memindahkan ekspor ke disk privat, salin berkas ke disk tujuan lalu
     perbarui `storage_disk` batch terkait (atau terbitkan ulang batch).
   - Gunakan bucket object storage **privat** untuk dokumen dan arsip backup; jangan memberi akses anonymous download
     pada bucket yang menyimpan dokumen pengguna, ekspor pajak, atau cadangan.
   - Pada beberapa replika tanpa volume bersama, set `EXPORT_DISK=s3` agar berkas ekspor tidak hilang.
