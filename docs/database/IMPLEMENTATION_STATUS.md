# Implementation Status — Database Modules

> **Last updated:** 2026-12-28
>
> **Rilis:** `v3.9.5` (2026-12-28, issue [#2202](https://github.com/gmedia/erp/issues/2202)): Patch release `5` PR sejak `v3.9.4` (#2193, #2195, #2198, #2199, #2201) — snapshot stok tanpa window `ROW_NUMBER()` (median solo `19,95×` dan konkurensi P=8 `26,9×` pada 1 juta gerakan stok, JSON identik byte-per-byte), memo scope `posted_sums` & push-down akun kas (`cash-flow` ~`6,45×` solo), tren bulanan tanpa lookup `accounts` & inner agregat dibatasi akun COA (`fin_dashboard` solo `3.947,4 → 2.920,9 ms` di atas kode ber-`#2193`, 9 skenario JSON identik byte-per-byte); harness `assistant:eval` memisahkan `security_violations` (ambang 0 khusus kebocoran pola/tool terlarang dieksekusi) dari `refusal_accuracy` (ambang 90) plus `answer_excerpt` pada kasus gagal, fixture `pending_approvals` nyata dalam transaksi rollback, rubric `trap-006`/`trap-008` lebih proporsional, dan `RefusalDetector` mengenali frasa pasif/Markdown/rantai verba (`RefusalDetector` hanya dipakai harness eval, prompt chat & 26 tool produksi tidak berubah). `0` migrasi baru (`398` tetap) dari `v3.9.4`, tanpa tabel (`306`), izin (`640`), menu (`208`), atau endpoint API baru, tanpa seeder wajib; `package-lock.json`/`composer.lock` dan `resources/js`/native Android tidak berubah; APK `29` (`v3.9.4`) tetap dipakai secara fungsional identik (Android di repo diberi penanda `versionCode 30` / `versionName "3.9.5"`); `--with-assistant` tidak wajib untuk prompt tetapi disarankan bila memakai profil `assistant-queue` agar image container seragam; rollback server ke image `v3.9.4` aman sebagai rollback image saja; `1.300` berkas Pest (`+0`) dan `37` unit test frontend (`+0`, `361` test lulus), `340` spec E2E web aktif CI (`+0`); panduan upgrade [docs/upgrade/v3.9.4-to-v3.9.5.md](../upgrade/v3.9.4-to-v3.9.5.md); baseline empiris `main @ f3ec5e16d`. Sebelumnya `v3.9.4` (2026-12-28, issue [#2190](https://github.com/gmedia/erp/issues/2190)): Patch release `14` PR sejak `v3.9.3` (#2161, #2167, #2168, #2169, #2170, #2171, #2173, #2175, #2181, #2182, #2183, #2184, #2185, #2187) — perbaikan tampilan ponsel laporan Neraca/Laba Rugi/Perbandingan (nilai total berlabel tidak terpotong), CRM inbox (badge status seragam & target sentuh layak), MES (judul antrean terlihat di layar pertama), pagination per-page `Baris per halaman` (`x` selaras tepi isi kartu atas & bawah), UI mobile Peminjaman Kendaraan (tombol unggah `44px` berikon kamera, link `Kembali ke daftar` `44px` tetap `role="link"`) beserta skema QR deep link `null` bila `CAPACITOR_APP_ID` tidak disetel (`qrcode_deep_link` null-safe) dan banner peringatan base URL localhost, perbaikan reader `/user-guide` (pencarian `44px`, daftar `max-h-72`, tabel scroll internal, terjemahan `user_guide.*`, koreksi pemetaan `page-help-map` dan konten 4 panduan), scroll ke anchor `h2` (`#hash` dan `?section=`) dan link panel `?` ber-`#section`, resolusi 46 tautan silang `.md` antar panduan menjadi rute SPA, data demo uang muka pelanggan terisi lintas status lewat drop-in idempoten serta perbaikan factory/seeder kategori customer realistis non-Lorem dan `DemoWmsBinWaveSeeder` idempoten, lokalisasi judul/isi notifikasi persetujuan dan label jenis dokumen (id/en) tanpa CamelCase mentah, tombol **Tanya AI tentang bagian ini** di panel bantuan `?` yang membuka drawer Asisten dengan `page_context` terstruktur (benar-benar dikirim ke backend, bukan lagi `null`, dengan proteksi kirim ganda), perbaikan harness `assistant:eval` (fixture `seed` dijalankan di transaksi rollback, pemanggilan tool `denied`/`invalid_arguments` tidak dihitung pelanggaran keamanan, `format_violations` disclaimer terpisah dari `security_violations`, pencocokan fakta angka berbatas digit), frasa penolakan Indonesia di `RefusalDetector`, status `not_linked` pada `my_pending_approvals` untuk akun tanpa data karyawan, serta prompt Asisten lebih jelas (aturan `diterjemahkan`/`translated` eksplisit, grounding `guide_slug`/`guide_section` ter-whitelist, prioritas `report_link`, aturan `not_linked`); dan panel **Metrik Sumber Daya** admin Fase 1 di `/system-health` lewat endpoint baru read-only `GET /api/system-health/metrics` (izin `system_health` yang sudah ada, cache 20 detik, isolasi probe per sumber, tanpa IP/path ke klien). `0` migrasi baru (`398` tetap) dari `v3.9.3`, tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), tanpa seeder wajib; `package-lock.json` dan `composer.lock` tidak berubah; Android naik ke `versionCode 29` / `versionName "3.9.4"` agar bundel web UI ponsel & bantuan AI terbaru ikut di dalam APK (tidak ada perubahan kode Java native baru sejak `v3.9.3`); pengguna Asisten mode `llm` disarankan upgrade dengan `--with-assistant` karena prompt & instruksi `not_linked` dibangun di proses worker antrean Asisten; rollback server ke image `v3.9.3` aman sebagai rollback image saja; `1.300` berkas Pest (`+4` dari `1.296`) dan `37` unit test frontend (`+5` dari `32`, `361` test unik), `340` spec E2E web aktif CI (`+1` dari `339`); panduan upgrade [docs/upgrade/v3.9.3-to-v3.9.4.md](../upgrade/v3.9.3-to-v3.9.4.md); baseline empiris `main @ ac47f6404`. Sebelumnya `v3.9.3` (2026-12-27, issue [#2158](https://github.com/gmedia/erp/issues/2158)): Patch release `6` PR sejak `v3.9.2` (#2147, #2151, #2153, #2155, #2149, #2157) — perbaikan crash fatal aplikasi Android saat tombol aktivasi push ditekan tanpa FirebaseApp melalui plugin Java `SafePushNotificationsPlugin` (cukup `call.reject`, proses tidak mati, toast gagal lokal tetap tampil; membutuhkan APK `versionCode 28` karena perubahan native Java), pemasangan kembali `NotificationBell` di header aktif `AppSidebarHeader` (sebelumnya hanya ada di `AppHeaderLayout` yang tidak terpakai), perbaikan dropdown lonceng yang selalu kosong karena `refetchQueries` melewati query `enabled: false` menjadi query `enabled: open` terkontrol, lokalisasi label lonceng (`lang/{en,id}/notifications.json`, `useTranslation`), penutupan dropdown saat klik `Open`, pembatasan navigasi klik push ke path internal `/...`, serta 3 berkas spec E2E Android (`tests/e2e-android/`, `11` test WebView APK emulator API 34) dan 5 unit test helper push baru. `0` migrasi baru (`398` tetap) dari `v3.9.2`, tanpa tabel (`306`), izin (`640`), menu baru (`208`), maupun seeder wajib; endpoint API notifikasi tidak berubah; Android naik ke `versionCode 28` / `versionName "3.9.3"`; `1.296` berkas Pest (`+0`), `32` berkas unit test frontend (`+1`), `339` spec E2E web aktif CI (`+0`); panduan upgrade [docs/upgrade/v3.9.2-to-v3.9.3.md](../upgrade/v3.9.2-to-v3.9.3.md); baseline empiris `main @ 3a5a93f03`. Sebelumnya `v3.9.2` (2026-12-27, issue [#2144](https://github.com/gmedia/erp/issues/2144)): Patch release `7` PR sejak `v3.9.1` (#2135, #2136, #2137, #2139, #2138, #2141, #2143) — agregasi SQL cash-flow & tren bulanan dan cursor keyset GL lewat subquery entri, snapshot `stock_monitor` window `ROW_NUMBER()` + pre-agregasi bucket aging AR/AP (opsi `includeAr`/`includeAp`), tampilan ponsel empat laporan keuangan (scroller tunggal sticky kolom akun, filter Sheet ringkas, `dvh`), widget dan pintasan `/dashboard` berdasarkan izin karyawan (`data.totals` lama tetap), tampilan ponsel `/assistant` dan perbaikan auto-scroll pesan (viewport native, Sheet riwayat, chip saran wrap >=44px), penghapusan span label tahun fiskal `sr-only` ganda yang merusak E2E i18n Neraca di `main`, serta tool Asisten `ar_aging_summary`/`ap_aging_summary` yang hanya query sisi terkait. `0` migrasi baru (`398` tetap) dari `v3.9.1`, tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), tanpa seeder wajib; Android naik ke `versionCode 27` / `versionName "3.9.2"` agar APK memuat bundel aset UI mobile baru; `1.296` berkas Pest (`+0`) dan `31` unit test frontend (`+0`), `339` spec E2E aktif CI (`+2`); panduan upgrade [docs/upgrade/v3.9.1-to-v3.9.2.md](../upgrade/v3.9.1-to-v3.9.2.md); baseline empiris `main @ 3d00d90fc`. Sebelumnya `v3.9.1` (2026-12-26, issue [#2128](https://github.com/gmedia/erp/issues/2128)): Patch release `6` PR sejak `v3.9.0` — diagnostik pra-upgrade read-only `scripts/ops/pre-upgrade-check.sh`, pengisian awal draf tidak lagi memakai hasil `LIKE` parsial sebagai ID produk/departemen/pelanggan/kendaraan, `assistant_supports_tools` dan `assistant_max_output_units` (clamp `64..16384`) benar-benar dipakai orchestrator, fallback `locale: 'en'` `search_user_guide` ke korpus Indonesia, panduan Asisten diperbarui ke `26` alat, `assistant-queue` `stop_grace_period` `130s` dan reaper terjadwal `assistant:reap-stuck` tiap 5 menit (opsi `--minutes` integer/string numerik), opsi `upgrade-onprem.sh --with-assistant`, `queued_overdue_count` dan tampilan sisa token di UI, penyempitan `DRAFT_INTENT` tanpa filler alat plus rute halaman aktif tersanitasi di prompt, serta kuota harian bawaan per pengguna `100.000` → `500.000` melalui `1` migrasi aditif settings-only dari `v3.9.0` (`398` total) yang hanya mengubah nilai `'100000'` (`down()` no-op); tanpa tabel (`306`), izin (`640`), atau menu baru (`208`), tanpa seeder wajib (`PermissionSeeder`/`MenuSeeder` tidak diperlukan); `1.296` berkas Pest (`+3`) dan `31` unit test frontend (`+0`); panduan upgrade [docs/upgrade/v3.9-to-v3.9.1.md](../upgrade/v3.9-to-v3.9.1.md); baseline empiris `main @ 31be5b23c`. Sebelumnya `v3.9.0` (2026-12-26, issue [#2111](https://github.com/gmedia/erp/issues/2111)): Release cut `11` PR sejak `v3.8.0` — uang muka pelanggan sebagai liabilitas kontrak (PSAK 115) beserta pemakaian ke faktur, antarmuka, laporan, dan aplikasi mata uang asing dengan penyesuaian pendapatan (ISAK 122 / PSAK 221), satu rumus sisa faktur yang mengurangi `down_payment_applied`, perbaikan penghapusan penerimaan draf serta kesetaraan `amount_received` dan aging AR per tanggal untuk giro mundur dan PPh berslip, tindak lanjut keamanan (pencabutan token saat ganti/reset kata sandi, log `password_changed`, satu email persetujuan lewat jalur notifikasi, masker `pdf_signature_path` di Audit Log, label halaman kata sandi EN/ID), hapus pelanggan/pemasok/produk terpakai menjawab `422` alih-alih `500`, dan isolasi unit test serta refresh shard CI; `6` migrasi aditif dari `v3.8.0` (`397` total), `2` tabel baru (`306`), `4` izin baru (`640`), `1` menu baru (`208` setelah `MenuSeeder`), `0` panduan baru (`97`), tanpa seeder izin wajib (`MenuSeeder` opsional untuk menu sidebar dan `PermissionPresetSeeder` opsional untuk definisi paket `finance`); `1.293` berkas Pest (`+16`) dan `31` unit test frontend (`+1`); panduan upgrade [docs/upgrade/v3.8-to-v3.9.md](../upgrade/v3.8-to-v3.9.md); baseline empiris `main @ a8e9e65c4`. Sebelumnya `v3.8.0` (2026-12-24, issue [#2089](https://github.com/gmedia/erp/issues/2089)): Release cut `7` PR sejak `v3.7.1` — login kata sandi memeriksa 2FA dan admin bisa mereset 2FA pengguna lain (izin baru `user.reset_two_factor`), kontak dan penanda tangan PDF per perusahaan dengan gambar tanda tangan di disk privat, lampiran jurnal dan faktur pelanggan, kata sandi saat ini wajib saat mengganti kata sandi, email notifikasi memakai SMTP dari Pengaturan, serta listener berjalan sekali per kejadian; `3` migrasi aditif dari `v3.7.1` (`391` total), `1` izin baru (`636`), tanpa tabel/menu/panduan baru dan tanpa seeder wajib; `1.277` berkas Pest (`+15`) dan `30` unit test frontend (`+3`); panduan upgrade [docs/upgrade/v3.7-to-v3.8.md](../upgrade/v3.7-to-v3.8.md); baseline empiris `main @ ac96102d7`. Sebelumnya `v3.7.1` (2026-12-24, issue [#2072](https://github.com/gmedia/erp/issues/2072)): Patch release tanpa migrasi berisi `3` PR sejak `v3.7.0` — paket izin bawaan ikut terpasang oleh `install-onprem.sh --init-reference`, pengirim contoh `no-reply@example.com` ditolak saat **Kirim Email**, `address` pelanggan wajib di API (`422`, sebelumnya `500` saat membuat), kanal log `deprecations` untuk Octane, scheduler berhenti bersih saat `SIGTERM`, dan volume `app_logs` agar log bertahan lintas upgrade; `388` migrasi, `304` tabel, `635` izin, dan `207` menu tetap; `1.262` berkas Pest (`+2`) dan `27` unit test frontend (`+0`); panduan upgrade [docs/upgrade/v3.7-to-v3.7.1.md](../upgrade/v3.7-to-v3.7.1.md); baseline empiris `main @ 8fc279223`. Sebelumnya `v3.7.0` (2026-12-24, issue [#2064](https://github.com/gmedia/erp/issues/2064)): Release cut `12` PR sejak `v3.6.0` — paket izin siap pakai (enam bawaan), batas pemberian izin pada izin yang dimiliki pelaku, PDF berkop perusahaan untuk tujuh dokumen dan email untuk tiga dokumen, impor Excel/CSV pelanggan, produk, harga, dan bagan akun, pembalik jurnal manual, batas kredit di formulir pelanggan, serta perbaikan penagihan retur dan pembatalan faktur; `1` migrasi aditif dari `v3.6.0` (`388` total), dua tabel baru (`304`), `PermissionPresetSeeder` wajib dijalankan sesudah migrasi, tanpa izin/menu/panduan baru; `1.260` berkas Pest (`+12`) dan `27` unit test frontend (`+3`); panduan upgrade [docs/upgrade/v3.6-to-v3.7.md](../upgrade/v3.6-to-v3.7.md); baseline empiris `main @ 253aaa208`. Sebelumnya `v3.6.0` (2026-12-24, issue [#2038](https://github.com/gmedia/erp/issues/2038)): Release cut Tahap 1 — data dipisah per perusahaan dan cabang, enam ekspor XML Coretax mengikuti contoh resmi DJP (`6/6`; belum ada uji impor nyata ke portal Coretax), perbaikan PPN/piutang/nota kredit, instalasi baru siap pakai (`erp:bootstrap-company`, `13` cek Go-Live Readiness), penyusutan per perusahaan, tindak lanjut #1999–#2002, dan Paket 1A #2030–#2033; `14` migrasi aditif dari `v3.5.0` (`387` total), tanpa tabel/izin/menu/panduan baru; `1.248` berkas Pest (`+76`) dan `24` unit test frontend (`+4`); panduan upgrade [docs/upgrade/v3.5-to-v3.6.md](../upgrade/v3.5-to-v3.6.md); baseline empiris `main @ 1f24512de`. Sebelumnya `v3.5.0` (2026-12-22, issue [#1904](https://github.com/gmedia/erp/issues/1904)): Release cut zero-migration — patch keamanan `plist` `5.0.1` (`GHSA-rwwr-mcmf-whxp`) dan `league/commonmark` `2.11.1` (`GHSA-3jp3-hwvj-8g9p`), tool Asisten AI read-only `MonthEndCloseReadinessTool` + 2 prompt ringkasan eksekutif EN/ID, validasi klien pra-unggah berkas & header CSV migrasi data, perbaikan audit visual 4-mode (`bpa-rules`, `emeterai`, `system-health`, `Switch`/`RadioGroup`, stepper mobile `data-migration`), E2E `stock-movement` deterministik, penyelarasan Prettier, percepatan Pest, aturan wajib `tmpfs` worker sewaan non-demo, dan right-sizing shard CI `10` Pest + `7` E2E; tanpa migrasi baru dari `v3.4.0` (`373` migrasi tetap), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru; `1.172` berkas Pest (`+1`) dan `20` unit test frontend (`+1`); `74` berkas layanan & `26` tool Asisten AI; `0` advisory npm/composer; panduan upgrade [docs/upgrade/v3.4-to-v3.5.md](../upgrade/v3.4-to-v3.5.md); baseline empiris `main @ 16a91f793`. Sebelumnya `v3.4.0` (2026-12-21, issue [#1870](https://github.com/gmedia/erp/issues/1870)): Release cut ops completeness, phpseclib patch, container hygiene & CI speedup — patch keamanan `phpseclib/phpseclib` `4.0.4 → 4.0.5` (`5` advisory termasuk HIGH `GHSA-r4vx-8c4x-f5m8`), webhook kegagalan backup terjadwal `system_health.backup.failed` + contoh verifikasi HMAC PHP, root `.dockerignore` + layer `http/Dockerfile` lebih ramping + penghapusan label `maintainer` bermerek, pembersihan drift Prettier, dan percepatan CI/test (skip rebuild base image, mapping affected-tests, `RefreshDatabaseSeededOnce`, refresh shard Pest/E2E, `Run Duster` ter-scope); tanpa migrasi baru dari `v3.3.0` (`373` migrasi tetap), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru; `1.171` berkas Pest (`+0`) dan `19` unit test frontend tetap; `0` advisory npm/composer; panduan upgrade [docs/upgrade/v3.3-to-v3.4.md](../upgrade/v3.3-to-v3.4.md); baseline empiris `main @ ee9426635`. Sebelumnya `v3.3.0` (2026-12-21, issue [#1844](https://github.com/gmedia/erp/issues/1844)): Release cut **Faster Cutover & Unattended Ops** — paket ZIP templat cutover + API referensi cabang/gudang (`GET /api/data-migration/templates/{sourceSystem}/bundle`, `GET /api/data-migration/references`), switch baris ilustrasi + panel Referensi Cabang & Gudang di wizard cutover, webhook peringatan HTTPS eksternal `SYSTEM_HEALTH_ALERT_WEBHOOK_*` (guard SSRF publik `HTTPS:443`, HMAC, antrean `default`), dan `SPLIT-BRAIN WARNING` upgrade yang melaporkan `APP_IMAGE` aktual; tanpa migrasi baru dari `v3.2.1`/`v3.2.0` (`373` migrasi tetap), tanpa berkas route/controller/model/menu/izin/seeder/factory/panduan baru (`+2` endpoint di `routes/api/data-migration.php`, tetap `160` berkas route API); `1.171` berkas Pest (`+3`) dan `19` unit test frontend tetap; `0` advisory npm/composer; panduan upgrade [docs/upgrade/v3.2-to-v3.3.md](../upgrade/v3.2-to-v3.3.md); baseline empiris `main @ 75189b162`. Sebelumnya `v3.2.1` (2026-12-21, issue [#1834](https://github.com/gmedia/erp/issues/1834)): Patch release hardening rehearsal pilot End-to-End & pembaruan dependensi — `6` temuan rehearsal image `v3.2.0` diterapkan (`system-health:run` di `install-onprem.sh`, `SPLIT-BRAIN WARNING` di `upgrade-onprem.sh` + uji runtime stub-docker, `CREATE`/`DROP` pada `--help` `backup-restore-drill.sh`, `proxy_hide_header X-Content-Type-Options;` di `docker/compose/nginx-prod.conf`, dokumentasi gerbang ketat HTTPS `11/12` & `HTTPS_PORT`), `--init-reference` hanya `PermissionSeeder` + `MenuSeeder` (petunjuk `erp:bootstrap-company`), akun duplikat `41510 Sales Discounts` dihapus dari preset COA `trading` (`41900 Sales Discount` kanonik), bump `shivammathur/setup-php`, `composer-minor-patch` (`5` update), dan `npm-minor-patch` (`19` update); tanpa migrasi baru dari `v3.2.0`/`v3.1.1`/`v3.1.0` (`373` migrasi tetap), tanpa route/controller/model/menu/izin/seeder/factory/panduan baru; `1.168` berkas Pest dan `19` unit test frontend tetap; `0` advisory npm/composer; baseline empiris `main @ 14255762f`. Sebelumnya `v3.2.0` (2026-12-20, issue [#1825](https://github.com/gmedia/erp/issues/1825)): Release cut **Pilot Go-Live Kit** — CLI `erp:bootstrap-company` dengan preset COA industri (`general|trading|services|manufacturing`, jurnal pembukaan nol, idempoten, aturan pajak per perusahaan, sinkronisasi izin penuh), script upgrade rolling & rollback on-premise `scripts/ops/upgrade-onprem.sh` (backup-first, `--entrypoint php`, 2× `nginx -s reload`, tanpa `optimize:clear`, `assistant-queue`, `queue_heartbeat`, `erp:doctor --strict`, `APP_IMAGE` atomik) + runbook [docs/operations/on-premise-upgrade-rollback.md](../operations/on-premise-upgrade-rollback.md), ekspor templat cutover CSV/XLSX (`MigrationTemplateExporter`, endpoint `GET /api/data-migration/templates/{sourceSystem}/{entityType}`, tombol unduh di `/settings/data-migration`), perbaikan race `offline_namespace_missing`, pemolesan bahasa Indonesia Go-Live Readiness, urutan MES deterministik, dokumentasi [checklist pilot go-live](../operations/pilot-go-live-checklist.md), dan hardening Nightly E2E; tanpa migrasi baru dari `v3.1.1` maupun `v3.1.0` (`373` migrasi tetap), tanpa controller/model/menu/izin/seeder/factory/panduan baru (`+1` endpoint di `routes/api/data-migration.php`, tetap `160` berkas route API); `1.168` berkas Pest (`+3`) dan `19` unit test frontend (`+1`); panduan upgrade [docs/upgrade/v3.1-to-v3.2.md](../upgrade/v3.1-to-v3.2.md). Sebelumnya `v3.1.1` (2026-12-19, issue [#1807](https://github.com/gmedia/erp/issues/1807)): patch performa & hardening produksi — optimasi bootstrap `/api/me` (`<= 5` query hangat, cache bersama Valkey, mode slim `X-Include-Translations: 0`, `ETag`/`304` terjemahan content-hashed aman HA), cache i18n klien, lokalisasi Go-Live Readiness `id`/`en`, hardening instalasi on-premise greenfield (`mariadb-client`, `--env-file`, prioritas `AWS_PRIVATE_BUCKET`, bootstrap kesiapan hari pertama; verifikasi `12/12` `erp:doctor --strict`), presisi attestation CI, dan benchmark Octane HA `v3.1.1`; tanpa migrasi baru dari `v3.1.0` (`373` migrasi tetap), tanpa route/model/menu/izin/panduan baru; `1.165` berkas Pest (`+1`) dan `18` unit test frontend (`+1`). Sebelumnya `v3.1.0` (2026-12-19, issue [#1793](https://github.com/gmedia/erp/issues/1793)): Release cut Enterprise On-Premise Production Readiness & CI/Docs Quick Wins — stack produksi Docker Compose turnkey + installer non-seed + drill backup/restore terenkripsi, `php artisan erp:doctor`, Go-Live Readiness Checklist, validasi skema XSD Coretax `v2026.1` (`6` XSD + validator anti-XXE + endpoint + dialog UI), External API v1 Integrator Pack (OpenAPI 3.1 / Postman v2.1 / TypeScript SDK), suite `k6` + laporan benchmark 2-node Octane HA, workflow CI DR mingguan (run `50484085022` SUCCESS), dan `npm audit` `0 vulnerabilities`; tanpa migrasi baru dari `v3.0.1` (`373` migrasi tetap; `+1` migrasi aditif dari `v3.0.0`), tanpa route/model/menu/izin/panduan baru; panduan upgrade [docs/upgrade/v3.0-to-v3.1.md](../upgrade/v3.0-to-v3.1.md). Sebelumnya `v3.0.1` (2026-12-19, issue [#1763](https://github.com/gmedia/erp/issues/1763)): patch hardening keamanan & integritas akuntansi (`23/23` temuan audit `v2.2.0..v3.0.0`, laporan [audit/v2.3-v3.0-security-review-2026-12-19.md](../audit/v2.3-v3.0-security-review-2026-12-19.md)) dan remediasi audit visual 4-mode `21` route `v2.3.0–v3.0.0` — `1` migrasi aditif (`373` total): `2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php`; tanpa route/model/menu/izin/panduan baru. Sebelumnya `v3.0.0` (2026-12-19, issue [#1733](https://github.com/gmedia/erp/issues/1733)): Track 9A Enterprise Group Accounting — Parallel Multi-Book `STATUTORY`/`IFRS`/`TAX`, IC Unrealized Inventory Profit Elimination, PSAK 73/IFRS 16 Leases, Multi-Book Bridge & integrasi konsolidasi (`G7`); Track 9B Advanced Shop-Floor & Process Manufacturing — Finite CRP, Process Co/By-Product Joint Cost Allocation, PLM Engineering Change Orders, Shop-Floor Tablet MES 1-tap + GS1-128 (`G12`); Track 9C Skala 50 Juta Baris GL, OpenTelemetry OTLP & Paket Audit ITGC Big-4 (`G8` & `D8`) — `15` migrasi aditif (`372` total, `302` tabel aktif), akun COA `12500`/`12510`/`22500`, `6` menu baru (`207`), `32` izin baru (`635`), `6` panduan baru (`97`), `160` route API, `299` model, `135` seeder, `1.151` Pest, `333` E2E aktif; panduan upgrade [docs/upgrade/v2.4-to-v3.0.md](../upgrade/v2.4-to-v3.0.md). Sebelumnya `v2.4.0` (2026-12-18, issue [#1666](https://github.com/gmedia/erp/issues/1666)): Track 8A On-Premise AI OCR, 3-Way Match & Anomaly Guard (`G11`) dan Track 8B Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (`G10`) — `7` migrasi aditif (`357` total, `288` tabel aktif), `2` menu baru (`201`), `13` izin baru (`603`), `2` panduan baru (`91`), `150` route API, `285` model, `116` seeder, `1.128` Pest, `326` E2E aktif; panduan upgrade [docs/upgrade/v2.3-to-v2.4.md](../upgrade/v2.3-to-v2.4.md). Sebelumnya `v2.3.0` (2026-12-17, issue [#1625](https://github.com/gmedia/erp/issues/1625)): Track 7A Guided Cutover & Opening Balance Migration Engine (`G8`), Track 7B-1 Kontrabon & 3-Stage Giro Mundur (`G9` Wave 1), Track 7B-2 SNAP BI Banking, Peruri e-Meterai & Marketplace ATP Buffer (`G9` Wave 2), dan Track 7C Offline RF WMS PWA & Scoped Integration Platform (`G12` Wave 1) — `16` migrasi aditif (`350` total, `280` tabel aktif), akun COA `39900`/`11150`/`21170`, `6` menu baru (`199`), `19` izin baru (`590`), `5` panduan baru (`89`), `146` route API, `277` model, `106` seeder, `1.118` Pest, `321` E2E aktif; panduan upgrade [docs/upgrade/v2.2-to-v2.3.md](../upgrade/v2.2-to-v2.3.md). Sebelumnya `v2.2.0` (2026-12-17, issue [#1575](https://github.com/gmedia/erp/issues/1575)): pemolesan UX/design system (tipografi IBM Plex Sans/Mono self-hosted, date-time picker shadcn, menu Rekrutmen bertingkat, redesain CRM/Finance/Vehicle Loans/Tax Reconciliation, audit visual `18/18` desktop+mobile light/dark), resiliensi `429` tanpa auto-logout, demo seeder realistis pasca-`v1.8.0`, percepatan CI/shard (`Pest` `12` / `E2E` `10` time-balanced), kebijakan Dependabot + audit CI, dan patch keamanan Symfony/Guzzle; **tanpa migrasi, model, menu, atau izin baru** (skema identik dan kompatibel dengan `v2.1.1`). Sebelumnya `v2.1.1` (2026-12-15, issue [#1495](https://github.com/gmedia/erp/issues/1495)): patch keamanan pasca-audit Track 6C ([#1485](https://github.com/gmedia/erp/issues/1485), laporan [audit/track-6c-security-review-2026-12-15.md](../audit/track-6c-security-review-2026-12-15.md)) — hardening CRM omnichannel ([#1494](https://github.com/gmedia/erp/pull/1494)/[#1489](https://github.com/gmedia/erp/issues/1489)), Field Sales/Marketplace ([#1492](https://github.com/gmedia/erp/pull/1492)/[#1490](https://github.com/gmedia/erp/issues/1490)), upgrade dependensi ([#1493](https://github.com/gmedia/erp/pull/1493)/[#1491](https://github.com/gmedia/erp/issues/1491)), CI Pest `12`/E2E `10` shard ([#1486](https://github.com/gmedia/erp/pull/1486)/[#1484](https://github.com/gmedia/erp/issues/1484)), dan auto-load route API ([#1487](https://github.com/gmedia/erp/pull/1487)/[#1483](https://github.com/gmedia/erp/issues/1483)); tanpa migrasi/model/menu baru. Sebelumnya `v2.1.0` (2026-12-15, issue [#1480](https://github.com/gmedia/erp/issues/1480)): Track `6C` CRM Omnichannel (`T6C-CRM-PR1..4`), Field Sales GPS (`T6C-FS-PR1..4`), dan Marketplace (`T6C-MKT-PR1..4`) selesai (12 PR: #1464, #1465, #1466, #1468, #1467, #1469, #1473, #1475, #1472, #1474, #1478, #1479). Sebelumnya `v2.0.0` (2026-12-14, issue [#1438](https://github.com/gmedia/erp/issues/1438)): Track `6A` `PR1–PR10` ter-merge (`PR10` = [#1440](https://github.com/gmedia/erp/pull/1440), issue [#1422](https://github.com/gmedia/erp/issues/1422)); `v1.10.0` (interim): Track `6D` `8/8` PR, `5C-2` `PR3` (#1410), iOS ditunda (keputusan pemilik `2026-12-14`). Ringkasan di [CHANGELOG.md](../../CHANGELOG.md) `## [3.9.1]`, `## [3.9.0]`, `## [3.8.0]`, `## [3.7.1]`, `## [3.7.0]`, `## [3.6.0]`, `## [3.5.0]`, `## [3.4.0]`, `## [3.3.0]`, `## [3.2.1]`, `## [3.2.0]`, `## [3.1.1]`, `## [3.1.0]`, `## [3.0.1]`, `## [3.0.0]`, `## [2.4.0]`, `## [2.3.0]`, `## [2.2.0]`, `## [2.1.1]`, `## [2.1.0]`, `## [2.0.0]`, dan `## [1.10.0]`; panduan upgrade di [docs/upgrade/v3.9-to-v3.9.1.md](../upgrade/v3.9-to-v3.9.1.md), [docs/upgrade/v3.8-to-v3.9.md](../upgrade/v3.8-to-v3.9.md), [docs/upgrade/v3.7-to-v3.8.md](../upgrade/v3.7-to-v3.8.md), [docs/upgrade/v3.7-to-v3.7.1.md](../upgrade/v3.7-to-v3.7.1.md), [docs/upgrade/v3.6-to-v3.7.md](../upgrade/v3.6-to-v3.7.md), [docs/upgrade/v3.5-to-v3.6.md](../upgrade/v3.5-to-v3.6.md), [docs/upgrade/v3.4-to-v3.5.md](../upgrade/v3.4-to-v3.5.md), [docs/upgrade/v3.3-to-v3.4.md](../upgrade/v3.3-to-v3.4.md), [docs/upgrade/v3.2-to-v3.3.md](../upgrade/v3.2-to-v3.3.md), [docs/upgrade/v3.1-to-v3.2.md](../upgrade/v3.1-to-v3.2.md), [docs/upgrade/v3.0-to-v3.1.md](../upgrade/v3.0-to-v3.1.md), [docs/upgrade/v2.4-to-v3.0.md](../upgrade/v2.4-to-v3.0.md), [docs/upgrade/v2.3-to-v2.4.md](../upgrade/v2.3-to-v2.4.md), [docs/upgrade/v2.2-to-v2.3.md](../upgrade/v2.2-to-v2.3.md), [docs/upgrade/v2.1.1-to-v2.2.md](../upgrade/v2.1.1-to-v2.2.md), [docs/upgrade/v2.1.0-to-v2.1.1.md](../upgrade/v2.1.0-to-v2.1.1.md), [docs/upgrade/v2.0-to-v2.1.md](../upgrade/v2.0-to-v2.1.md), [docs/upgrade/v1.10-to-v2.0.md](../upgrade/v1.10-to-v2.0.md), dan [docs/upgrade/v1.9-to-v1.10.md](../upgrade/v1.9-to-v1.10.md).
>
> **Empirical repo baseline:** `main @ f3ec5e16d` (2026-12-28, rilis `v3.9.5`, diukur sebelum commit versi PR rilis) — dihitung ulang dengan perintah
> `find`/`rg` yang dapat diulang (rekursif):
> `162` berkas route API (`routes/api/*.php`, auto-glob di `routes/api.php`), `291` model Eloquent (`app/Models/*.php`; `304` berkas rekursif termasuk `13` trait di `Concerns/`), `215` kelas model memakai `HasPublicUlid` (`rg -l HasPublicUlid app/Models` menghasilkan `216` berkas termasuk berkas trait), `315` berkas controller (rekursif, termasuk trait), `398` migrasi (`database/migrations/*.php`; `0` baru sejak `v3.9.4`), `140` seeder (`database/seeders`, rekursif; termasuk `7` drop-in demo, `13` drop-in menu, `20` drop-in permission), `183` factory, `1.300` berkas `*Test.php` (`1.308` berkas PHP di `tests/Feature` + `tests/Unit`, `10` shard), `37` berkas unit test frontend (`tests/frontend-unit/*.test.mjs`, `361` test unik lulus), `340` spec Playwright web aktif CI (`165` direktori tingkat pertama, `164` aktif karena `visual-audit` dikecualikan `.github/ci/e2e-excluded.txt` dan `debug-table.spec.ts` berada di root `tests/e2e` di luar daftar direktori CI; `342` berkas `*.spec.ts` total, dihitung dengan `bash scripts/ci/e2e-select.sh --mode full`, `7` shard time-balanced), `231` halaman React (`resources/js/pages` `*.tsx`; `241` berkas total), `97` panduan pengguna (`docs/user-guide-*.md`), `75` berkas layanan & `26` tool Asisten AI, `6` berkas contoh resmi DJP sebagai acuan ekspor Coretax (`resources/schemas/coretax/*.xml`, menggantikan `6` XSD buatan sendiri), dan `3` skenario `k6`. Diukur pada database dev ter-seed yang dimigrasikan (`migrate --force`, tanpa seeder baru) saat rilis `v3.9.1` (struktur migrasi dan jumlah seeder tidak berubah pada `v3.9.2`–`v3.9.5`): `208` entri menu, `640` izin, `306` tabel (`SHOW TABLES`), `398` baris migrasi di tabel `migrations`, `6` paket izin bawaan, `1` perusahaan / `9` pengguna / `5` cabang / `3` buku akuntansi. Sejak `v3.9.2` tidak ada migrasi/permission/menu/tabel baru (`0` migrasi). Audit dependensi (diwariskan dari pengukuran 2026-12-26 rilis `v3.9.0`, lockfile tidak berubah): `composer audit --locked` `0` advisory, `npm audit --omit=dev` `0`, dan `npm audit` `4` temuan high pada paket `domutils`/`css-select`/`node-html-parser` di rantai dependensi pengembangan `@capacitor/assets`. Sejak `v3.9.4`: `+0` berkas test Pest, `+0` unit test frontend, `+0` spec E2E aktif CI, `0` migrasi, `0` seeder, `0` factory, `0` model, `0` trait model, `0` controller, `0` berkas route, `0` endpoint API baru, `0` tabel, `0` berkas `*.tsx` halaman React, `0` panduan, `0` menu, `0` izin. Paket `domutils`/`css-select` dev-only (`4` advisory high di rantai `@capacitor/assets`) tetap advisory pengembangan `fixAvailable: false` dari upstream, non-required di CI.
>
> **Baseline sebelumnya:** rilis `v3.9.0` (`main @ a8e9e65c4`, 2026-12-26: `162` route, `291` model tingkat atas [`304` berkas termasuk `13` trait], `216` berkas ber-ULID [`215` kelas], `397` migrasi [`6` aditif dari `v3.8.0`], `140` seeder, `183` factory, `1.293` test [`1.301` berkas PHP], `31` unit test frontend, `337` spec E2E [`165` direktori, `164` aktif], `231` halaman React, `97` panduan, `208` menu, `640` izin, `306` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.8.0` (`main @ ac96102d7`, 2026-12-24: `161` route, `289` model tingkat atas [`302` berkas termasuk `13` trait], `214` berkas ber-ULID [`213` kelas], `391` migrasi [`3` aditif dari `v3.7.1`], `138` seeder, `181` factory, `1.277` test [`1.285` berkas PHP], `30` unit test frontend, `336` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `636` izin, `304` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.7.1` (`main @ 8fc279223`, 2026-12-24: `160` route, `289` model tingkat atas [`301` berkas termasuk `12` trait], `214` berkas ber-ULID [`213` kelas], `388` migrasi [`0` aditif dari `v3.7.0`], `137` seeder, `181` factory, `1.262` test [`1.270` berkas PHP], `27` unit test frontend, `336` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `304` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.7.0` (`main @ 253aaa208`, 2026-12-24: `160` route, `289` model tingkat atas [`301` berkas termasuk `12` trait], `214` berkas ber-ULID [`213` kelas], `388` migrasi [`1` aditif dari `v3.6.0`], `137` seeder, `181` factory, `1.260` test [`1.268` berkas PHP], `27` unit test frontend, `336` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `304` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.6.0` (`main @ 1f24512de`, 2026-12-24: `160` route, `288` model tingkat atas [`300` berkas termasuk `12` trait], `213` berkas ber-ULID [`212` kelas], `387` migrasi [`14` aditif dari `v3.5.0`], `136` seeder, `180` factory, `1.248` test [`1.256` berkas PHP], `24` unit test frontend, `336` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.5.0` (`main @ 16a91f793`, 2026-12-22: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.4.0`], `135` seeder, `180` factory, `1.172` test [`1.180` berkas PHP], `20` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.4.0` (`main @ ee9426635`, 2026-12-21: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.3.0`], `135` seeder, `180` factory, `1.171` test [`1.179` berkas PHP], `19` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.3.0` (`main @ 75189b162`, 2026-12-21: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.2.1`], `135` seeder, `180` factory, `1.171` test [`1.179` berkas PHP], `19` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.2.1` (`main @ 14255762f`, 2026-12-21: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.2.0`], `135` seeder, `180` factory, `1.168` test [`1.176` berkas PHP], `19` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.2.0` (`main @ 8bf8d8fc1`, 2026-12-20: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.1.1`], `135` seeder, `180` factory, `1.168` test [`1.176` berkas PHP], `19` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.1.1` (`main @ ea01ea15e`, 2026-12-19: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.1.0`], `135` seeder, `180` factory, `1.165` test [`1.173` berkas PHP], `18` unit test frontend, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.1.0` (`main @ a63328dfd`, 2026-12-19: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`0` aditif dari `v3.0.1`], `135` seeder, `180` factory, `1.164` test [`1.172` berkas PHP], `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.0.1` (`main @ a957fcc36`, 2026-12-19: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `373` migrasi [`1` aditif], `135` seeder, `180` factory, `1.158` test [`1.166` berkas PHP], `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v3.0.0` (`main @ f8c730e5b`, 2026-12-19: `160` route, `299` model [`288` tingkat atas], `213` berkas ber-ULID [`212` kelas], `372` migrasi, `135` seeder, `180` factory, `1.151` test, `333` spec E2E [`164` direktori, `163` aktif], `224` halaman React, `97` panduan, `207` menu, `635` izin, `302` tabel, `1` perusahaan/`9` pengguna/`5` cabang/`3` buku akuntansi). Rilis `v2.4.0` (`main @ fd92e64a`, 2026-12-18: `150` route, `285` model [`274` tingkat atas], `200` berkas ber-ULID [`199` kelas], `357` migrasi, `116` seeder, `180` factory, `1.128` test, `326` spec E2E [`158` direktori, `157` aktif], `218` halaman React, `91` panduan, `201` menu, `603` izin, `288` tabel, `1` perusahaan/`9` pengguna/`5` cabang). Rilis `v2.3.0` (`main @ 7e62bbc3`, 2026-12-17: `146` route, `277` model [`266` tingkat atas], `192` berkas ber-ULID [`191` kelas], `350` migrasi, `106` seeder, `180` factory, `1.118` test, `321` spec E2E [`156` direktori, `155` aktif], `216` halaman React, `89` panduan, `199` menu, `590` izin, `280` tabel). Rilis `v2.2.0` (`main @ 7d2b9caf`, 2026-12-17: `139` route, `262` model [`251` tingkat atas], `181` berkas ber-ULID [`180` kelas], `334` migrasi, `93` seeder, `177` factory, `1.091` test, `317` spec E2E [`152` direktori], `198` halaman React, `84` panduan, `193` menu, `571` izin). Rilis `v2.1.1` (`main @ f0bd6b74`, 2026-12-15: `139` route, `262` model, `181` model ber-ULID [hitungan berkas termasuk trait], `334` migrasi, `92` seeder, `1.088` test, `152` direktori E2E, `84` panduan, `193` menu, `571` izin). Rilis `v2.1.0` (`main @ 2280350e`, 2026-12-15: `139` route, `262` model, `181` model ber-ULID, `334` migrasi, `92` seeder, `1.084` test, `152` direktori E2E, `84` panduan, `193` menu). Rilis `v2.0.0` (`main @ eb030176`, 2026-12-14: `134` route, `253` model, `173` model ber-ULID, `328` migrasi, `90` seeder, `1.057` test, `150` direktori E2E, `82` panduan, `188` menu). Rilis `v1.9.0` (`main @ 54255951`, 2026-12-14: `131` route, `246` model, `167` model ber-ULID, `318` migrasi, `88` seeder, `1.047` test, `146` direktori E2E, `80` panduan, `175` menu tidak dihitung ulang). Baseline `v1.9.0` awal (`main @ 71324628`, 2026-12-13: `127` route, `175` menu, `80` panduan, `236` model, `305` migrasi, `88` seeder, `157` model ber-ULID, `1.039` test). Angka rilis `v1.8.0` (`main @ b32f40ad`: `113` route, `158` menu, `74` panduan, `187` model, `241` migrasi, `67` seeder). Angka pascabiruprint `204` model dan `80` seeder dihitung tingkat atas; angka `v1.9.0` dihitung rekursif sehingga tidak sebanding langsung tanpa menyebutkan metodenya.
>
> **Purpose:** Referensi cepat untuk AI agent dan developer tentang status implementasi setiap modul database. Dokumen ini adalah satu-satunya sumber kebenaran untuk status implementasi — jangan duplikasi informasi ini di file desain individual.
>
> **Handoff:** Untuk status *pekerjaan* (siapa mengerjakan apa), gunakan https://github.com/gmedia/erp/issues — `task.md` sudah deprecated sejak 2026-11-17.

---

## Legend

| Icon | Status | Penjelasan |
|------|--------|------------|
| ✅ | Implemented | Migration, Model, Controller, Frontend, Factory, Tests — semua ada |
| 🔨 | Partial | Sebagian komponen sudah ada (mis. DB schema & model saja), sisanya pending |
| 📐 | Designed Only | Design doc ada, belum ada implementasi |
| 🚧 | In Progress | Sedang dikerjakan |

---

## Status Ringkas

| # | Module | Design Doc | Status | Catatan |
|---|--------|-----------|--------|---------|
| 00A | Products / Categories / Units | `00_products_design.md` | ✅ Implemented | CRUD `Product`, `ProductCategory`, `Unit`, factory, Pest & E2E lengkap |
| 00B | Products V2 (Pricing / BOM / Production / Subscriptions) | `00_products_design.md` | ✅ Implemented | `ProductPrice` (Phase 1B, `routes/api/product-prices.php`), `BillOfMaterial` + `ProductionOrder` (Phase 4B, `routes/api/manufacturing.php`), `SubscriptionPlan` + `CustomerSubscription` (Phase 4A, `routes/api/subscriptions.php`) — masing-masing punya Controller, Route, UI, Factory & Pest/E2E; lihat modul 39–50 di bawah |
| 01 | Chart of Accounts & Journal | `01_chart_of_accounts_design.md` | ✅ Implemented | |
| 10 | Pipeline (State Machine) | `10_pipeline_design.md` | ✅ Implemented | |
| 11 | Approval System | `11_approval_design.md` | ✅ Implemented | |
| 12 | Asset Management | `12_asset_management_design.md` | ✅ Implemented | |
| 13 | Purchasing (PR/PO/GR/SR) | `13_purchasing_design.md` | ✅ Implemented | |
| 14 | Inventory (Warehouse/Transfer/Opname) | `14_inventory_design.md` | ✅ Implemented | |
| 15 | Accounts Payable | `15_accounts_payable_design.md` | ✅ Implemented | PR #10 + auto-posting jurnal AP |
| 16 | Accounts Receivable | `16_accounts_receivable_design.md` | ✅ Implemented | PR #11 + auto-posting jurnal AR |
| 17 | General Ledger (Extended) | `17_general_ledger_design.md` | ✅ Implemented | PR #12 |
| 18 | Financial Reports | `18_financial_reports_design.md` | ✅ Implemented | PR #13 |
| 19 | Budget Management | `docs/budget-management-design.md` | ✅ Implemented | Pest OK; E2E #72 CRUD (`tests/e2e/budgets/`) + #75 variance report (`tests/e2e/budget-variance-report/`) |
| 20 | Financial Dashboard | — | ✅ Implemented | KPI / YoY; permission `financial_dashboard` |
| 21 | Aging Dashboard | — | ✅ Implemented | AR/AP aging; permission `aging_dashboard` |
| 22 | Asset Dashboard | — | ✅ Implemented | Asset distribution / alerts |
| 23 | Pipeline Dashboard | — | ✅ Implemented | Pipeline monitoring |
| 24 | Vehicle Loans | `docs/vehicle-loan-design.md` | ✅ Implemented | Request/pickup/return/security/dashboard/detail; approval + notifikasi (#568, #569) |
| 25 | System Health | — | ✅ Implemented | Endpoint `/api/system-health`, `/run`, dan `GET /api/system-health/readiness` (Go-Live Readiness Checklist `8` pemeriksaan `company`/`installation`, izin `system_health`, kartu `GoLiveReadinessCard`); backup & object storage health check |
| 26 | Security Logs | — | ✅ Implemented | Read-only + export; recording, retensi, dan alert |
| 27 | Audit Logs | — | ✅ Implemented | Read-only + export (`AuditLogController`); recording perubahan entitas |
| 28 | Notifications | — | ✅ Implemented | In-app + push FCM; device token API |
| 29 | Device Tokens | — | ✅ Implemented | Registrasi/penghapusan token perangkat (push notification) |
| 30 | User Guide | — | ✅ Implemented | API `/api/user-guide` untuk halaman Panduan Pengguna (91 user guide) |
| 31 | Social Login | `docs/social-login-design.md` | ✅ Implemented | OAuth state, policy, 2FA, ticket cleanup |
| 32 | Backup | — | ✅ Implemented | Scheduler `backup:run`/`clean`, hanya database (lihat `routes/console.php`, #694) |
| 33 | Asisten AI (F0 + F1 + F2) | `docs/ai-assistant-design.md` | ✅ Implemented | `routes/api/assistant.php`, 73 files di `app/Services/Assistant/`, 25 tools (21 read-only F1 + 4 draft actions F2), SSE streaming (`AssistantSseStreamResponder`), local `KnowledgeSearch`; user chat (`AssistantChatPanel`), guide-only O2, & admin usage statistics (`AssistantUsagePanel`, gated `assistant.admin`) di `pages/assistant/`; admin connection & chat test UI (`AssistantSettingsSection` / `AssistantConnectionTestPanel`) di `pages/admin-settings/` |
| 34 | Inter-Branch Clearing (`1999-IBC`) | `docs/user-guide-inter-branch-clearing.md` | ✅ Implemented | Per-line `branch_id` pada jurnal; auto-insert baris balancing Due From (asset) / Due To (liability) via akun `1999-IBC` |
| 35 | Currency Policy (IDR-Only → Multi-Currency FX) | `docs/user-guide-multi-currency.md` | ✅ Implemented | Kebijakan IDR-only (`v1.4.0`) telah digantikan Multi-Currency FX Phase 2A (lihat modul 41); IDR tetap mata uang fungsional default |
| 36 | Chunked Uploads | — | ✅ Implemented | `routes/api/uploads.php`, `app/Models/ChunkedUpload.php` (#813) |
| 37 | Mobile App (Capacitor Android Multi-Company Build) | `docs/mobile-multi-company-build.md`, `docs/capacitor-mobile-implementation-plan.md` | ✅ Implemented | Capacitor v8 Android-first plan (v3.6) & build guide multi-company netral (`<MOBILE_APP_ID_PREFIX>.app_<company_slug>`, template `com.example.erp`) |
| 38 | Company (Multi-Entity Master) | `docs/roadmap/module-priority-roadmap.md` | ✅ Implemented | `CompanyController` + `routes/api/companies.php` (ULID route key, T4D-PR1 #1069), `pages/companies/`; dipakai konsolidasi multi-entitas (modul 50) |
| 39 | Tax Engine & Coretax (Phase 1A) | `docs/roadmap/phase-1a-tax-coretax-blueprint.md`, `docs/user-guide-tax-coretax.md` | ✅ Implemented | `routes/api/tax-master.php`, `tax-invoices.php`, `coretax-exports.php` (`POST /api/coretax-exports/{coretax_export_batch}/validate`); model `TaxRule`, `TaxGroup`, `TaxInvoice`, `TaxDocumentLine`, `WithholdingTaxSlip`, `CoretaxExportBatch`, `CoretaxExportTemplate`; validasi `6` ekspor XML terhadap contoh resmi DJP (`resources/schemas/coretax/*.xml`, `#1954`–`#1991`; belum diuji impor ke portal Coretax) via `CoretaxXmlSchemaValidator` anti-XXE di job ekspor + dialog UI `/coretax-exports`; Pest `tests/Feature/Tax/` |
| 40 | Sales O2C & Document Sequences (Phase 1B) | `docs/roadmap/phase-1b-o2c-pricing-blueprint.md`, `docs/user-guide-sales-o2c.md` | ✅ Implemented | `SalesQuotation` → `SalesOrder` → `DeliveryOrder` → `CustomerInvoice` → `SalesReturn`/`CreditNote`, `ProductPrice` V2, `DocumentSequence` (`routes/api/sales-*.php`, `delivery-orders.php`, `product-prices.php`, `document-sequences.php`); E2E `sales-quotations`, `sales-orders`, `delivery-orders`, `sales-returns`, `product-prices` |
| 41 | Multi-Currency FX (Phase 2A, H3-Wave2) | `docs/user-guide-multi-currency.md` | ✅ Implemented | `Currency`, `ExchangeRate`, `FxRevaluation`/`FxRevaluationLine` (`routes/api/currencies.php`, `exchange-rates.php`, `fx-revaluations.php`); Pest `tests/Feature/Currency/`; E2E `multi-currency` |
| 42 | Treasury & Expense Management (Phase 3B) | `docs/user-guide-treasury-expense.md` | ✅ Implemented | Petty cash, cash advance, expense claim & kategori, cash flow forecast (`routes/api/petty-cash.php`, `treasury-expenses.php`, `cash-flow-forecast.php`); Pest `tests/Feature/Treasury/`; E2E `petty-cash`, `treasury-advances-claims`, `cash-flow-forecast` |
| 43 | Advanced WMS: Lot/Serial, Landed Cost, Reorder Point (Phase 2B) | `docs/user-guide-wms-advanced.md` | ✅ Implemented | `ProductLot`, `ProductSerial`, `LandedCost`, `WarehouseReorderPoint`, FIFO/FEFO alokasi, barcode lookup (`routes/api/product-lots.php`, `product-serials.php`, `landed-costs.php`, `warehouse-reorder-points.php`, `wms-barcode.php`); Pest `tests/Feature/Wms/`; E2E `lot-serial`, `landed-costs`, `reorder-points` |
| 44 | HRM, Payroll Indonesia & ESS (Phase 3A) | `docs/user-guide-hrm-payroll.md` | ✅ Implemented | Profil HR, absensi, cuti, lembur, penggajian (PPh 21 TER, BPJS), ESS (`routes/api/hr-*.php`, `payroll-rules.php`); Pest `tests/Feature/Hr/`; E2E `hr-attendance`, `hr-leaves`, `hr-overtime`, `hr-payroll`, `hr-ess` |
| 45 | CRM (Phase 2C) | `docs/user-guide-crm.md` | ✅ Implemented | `CrmLead`, `CrmOpportunity`, `CrmActivity` di atas mesin `Pipeline` (`routes/api/crm-*.php`); Pest `tests/Feature/Crm/`; E2E `crm` |
| 46 | Subscriptions & Recurring Billing (Phase 4A) | `docs/user-guide-subscriptions.md` | ✅ Implemented | `SubscriptionPlan`, `CustomerSubscription`, `SubscriptionBillingRecord`, `SubscriptionRevenueSchedule` (`routes/api/subscriptions.php`); Pest `tests/Feature/Subscriptions/`; E2E `subscriptions` |
| 47 | Manufacturing & MRP (Phase 4B) | `docs/user-guide-manufacturing-mrp.md` | ✅ Implemented | `BillOfMaterial`, `BomHeader`, `BomVersion`, `ProductionOrder`, `MrpRun` (`routes/api/manufacturing.php`); Pest `tests/Feature/Manufacturing/`; E2E `manufacturing` |
| 48 | Project Accounting & PSA (Phase 4C) | `docs/user-guide-projects-psa.md` | ✅ Implemented | `Project`, `ProjectTask`, `ProjectMilestone`, `ProjectTimesheet`, `ProjectRevenueRecognition` (`routes/api/projects.php`); Pest `tests/Feature/Projects/`; E2E `projects` |
| 49 | Webhooks & Scoped API Keys (Phase 4E) | `docs/user-guide-webhooks-api-keys.md` | ✅ Implemented | `WebhookEndpoint`, `WebhookDelivery`, `ApiKey`, `ApiKeyUsageLog` (`routes/api/webhooks.php`, `api-keys.php`, `external-v1.php`); External API v1 Integrator Pack (`GET /api/api-keys/integrator-pack/{format}` OpenAPI 3.1 / Postman v2.1 / TypeScript SDK + tombol unduh `/admin/api-keys`); Pest `tests/Feature/WebhooksApi/` |
| 50 | Multi-Entity Consolidation (Phase 4D) | `docs/user-guide-multi-entity-consolidation.md` | ✅ Implemented | `Company`, `IntercompanyTransaction`, `IntercompanyEliminationRule`, `ConsolidationRun`, `ConsolidationElimination` (`routes/api/companies.php`, `intercompany.php`, `consolidation.php`); E2E `multi-entity` |
| 51 | Business Health Check & Executive Board PDF (`BHC-PR1..7`) | `docs/user-guide-business-health-check.md` | ✅ Implemented | `BusinessHealthCheck`, `app/Actions/BusinessHealthCheck/`, `app/Services/BusinessHealthCheck/` (24 indikator/6 dimensi), `routes/api/business-health-checks.php`, `pages/reports/business-health-check/`; ekspor PDF Dompdf terkunci (`isRemoteEnabled=false`, `isPhpEnabled=false`, `chroot=base_path('public')`); Pest `tests/Feature/BusinessHealthCheck/` (4 berkas) + E2E `tests/e2e/reports/business-health-check.spec.ts` |
| 52 | Payment Gateway Adapters — Xendit & Duitku (`T5B-PG-PR1..7`) | `docs/user-guide-payment-gateways.md` | ✅ Implemented (opsional, nonaktif bawaan) | `PaymentGatewayConfig`, `PaymentIntent`, `PaymentWebhookEvent`, `app/Services/PaymentGateway/Drivers/`, `routes/api/payment-gateways.php`; VA/QRIS + webhook bertanda tangan; MDR `52210` via kliring dua-tahap `11130`; `is_active=false` bawaan; Pest `tests/Feature/PaymentGateway/` (7 berkas) + E2E `tests/e2e/payment-gateways/` |
| 53 | External Portal Identity — Pelanggan & Pemasok (`T5B-PR1` #1297) | `routes/api/portal.php` | ✅ Implemented (fondasi) | `PortalAccount` (ULID, terpisah dari `User`, terkunci `company_id` + `customer_id`/`supplier_id`), `routes/api/portal.php`, middleware `EnsureExternalPortalContext`; sisa alur portal pelanggan/vendor pada Track 5B |
| 54 | Bank H2H — AP Disbursement Batches (`T5B-PR10` #1313) | `routes/api/ap-disbursement-batches.php` | ✅ Implemented | `ApDisbursementBatch`, `ApDisbursementBatchItem`; maker-checker (SoD), checksum SHA-256, berkas instruksi bank pada disk privat, unduhan ber-otorisasi; AP Payment `confirmed` terkunci per batch |
| 55 | Native Retail POS (`T6C-POS-PR1..14`) | `docs/user-guide-pos-retail.md` | ✅ Implemented | `/api/pos/v1` + `pos-backoffice`; `PosTerminal`, `PosAuthSession`, `PosShift`, `PosOrder`, `PosOrderItem`, `PosPayment`, `PosRefund`, `PosRefundItem`, `PosCashMovement`, `PosStockVariance` (10 tabel); `pos_stock_variances` + kliring selisih stok `21160`; pajak Digunggung & B2B CoreTax; Pest `tests/Feature/Pos/` (12 berkas) + E2E `tests/e2e/pos/`; klien Flutter *white-label* di fork `gmedia/erp-pos-client` |
| 56 | Recruitment / ATS (`T6D-PR1` #1399, `PR2` #1400) | `docs/user-guide-hrm-talent.md#recruitment` | ✅ Implemented | `JobVacancy`, `JobApplicant`, `JobOffer` (`routes/api/recruitment.php`); konversi pelamar ke `Employee`; UI shadcn (`PR2`); Pest `tests/Feature/Hrm/RecruitmentTest.php` (`recruitment`); E2E `tests/e2e/hrm/recruitment.spec.ts` (#1411) |
| 57 | KPI & Performance Appraisal (`T6D-PR3` #1401, `PR4` #1407) | `docs/user-guide-hrm-talent.md#performance` | ✅ Implemented | `AppraisalCycle`, `KpiIndicator`, `EmployeeAppraisal`, `AppraisalScore` (`routes/api/performance.php`); Pest `tests/Feature/Hrm/PerformanceAppraisal*Test.php` (`performance`); UI kalibrasi (`PR4`); E2E `tests/e2e/hrm/performance.spec.ts` (#1411) |
| 58 | Complex Shift Scheduling (`T6D-PR5` #1402, `PR6` #1404) | `docs/user-guide-hrm-talent.md#shift-scheduling` | ✅ Implemented | Pola rotasi, pertukaran shift, dan lembur otomatis di atas `WorkShift`, `AttendanceRecord`, `OvertimeRequest` (`routes/api/shift-scheduling.php`); UI perencana rotasi (`PR6`); E2E `tests/e2e/hrm/shift-scheduling.spec.ts` (#1411) |
| 60 | Custom Fields & Pivot BI (`T6A-PR1` #1424 … `PR10` #1440 ter-merge; issue #1422) | `docs/roadmap/v1.9-v2.0-roadmap.md` §4.1 | ✅ Implemented (`PR1–PR10` merged, rilis `v2.0.0`; v2 `v2.4.0`) | `custom_field_definitions`, `custom_field_values` (`routes/api/custom-fields.php`); `pivot_report_definitions` + backend pivot BI (`routes/api/pivot-bi.php`); UI `/settings/custom-fields` (`PR5` #1433), form/daftar/filter (`PR6` #1436), ekspor/impor Excel (`PR7` #1437), UI `/reports/pivot-builder` & ekspor Excel (`PR9` #1431); hardening lintas-tenant, demo seeder idempoten, panduan [user-guide-custom-fields-pivot.md](../user-guide-custom-fields-pivot.md), dan E2E (`PR10` #1440); v2.4.0: 15 entitas, field `calculated` DAG, `lookup`, visibilitas bersyarat, dan Scheduled Pivot BI |
| 59 | Biometric Attendance Connector (`T6D-PR7` #1403, #1406 security) | `docs/user-guide-hrm-talent.md#biometric-attendance` | ✅ Implemented (backend) | `BiometricDevice`, `BiometricAttendanceLog` (`routes/api/biometric.php`, `biometric-ingest.php`); template biometrik tidak disimpan (whitelist payload + batas ukuran #1406); Pest `tests/Feature/Hrm/BiometricAttendanceTest.php` (`biometric`) |
| 61 | CRM Omnichannel Inbox (`T6C-CRM-PR1..4` #1464, #1465, #1466, #1468) | `docs/user-guide-crm.md` | ✅ Implemented (`4/4` PR merged, rilis `v2.1.0`) | `omnichannel_channels`, `omnichannel_conversations`, `omnichannel_messages` (ULID); `routes/api/omnichannel.php` + `omnichannel-webhooks.php`; adapter WhatsApp Cloud & Email, `PiiPseudonymizer`, ingest masuk idempoten; UI `/crm/inbox` & `/settings/omnichannel-channels`; Pest `tests/Feature/Crm/Omnichannel*Test.php` (9 berkas) + E2E `tests/e2e/crm/omnichannel-*.spec.ts` |
| 62 | Field Sales GPS Check-in (`T6C-FS-PR1..4` #1467, #1469, #1473, #1475) | `docs/user-guide-field-sales.md` | ✅ Implemented (`4/4` PR merged, rilis `v2.1.0`) | `field_sales_visits`, `field_sales_visit_photos` (ULID); `routes/api/field-sales.php`; check-in/check-out GPS, consent & retensi UU PDP (`FIELD_SALES_RETENTION_MONTHS`), foto chunk upload purpose `field_sales_visit_photo` di disk privat; UI `/field-sales/visits`; `DemoFieldSalesSeeder`; Pest `tests/Feature/FieldSales/` (5 berkas) + E2E `tests/e2e/field-sales/field-sales-visits.spec.ts` |
| 63 | Marketplace Connectors (`T6C-MKT-PR1..4` #1472, #1474, #1478, #1479) | `docs/user-guide-marketplace.md` | ✅ Implemented (`4/4` PR merged, rilis `v2.1.0`; adapter opsional) | `marketplace_connections`, `marketplace_product_mappings`, `marketplace_order_mappings`, `marketplace_sync_logs` (3 tabel ULID); `routes/api/marketplace.php` + `marketplace-webhooks.php`; sinkron stok/harga/pesanan + webhook publik + log; UI `/marketplace/connections` & detail; `DemoMarketplaceSeeder`; Pest `tests/Feature/Marketplace/` (13 berkas) + E2E `tests/e2e/marketplace/` |
| 64 | Guided Cutover & Opening Balance Migration (`Track 7A`, `G8`) | `docs/user-guide-data-migration.md` | ✅ Implemented (`v2.3.0`) | `migration_batches`/`migration_staging_rows`/`migration_batch_records`, akun `39900`, `routes/api/data-migration.php`, `/settings/data-migration`, `DemoCutoverMigrationSeeder` (opsional), Pest `tests/Feature/DataMigration/` + E2E `tests/e2e/data-migration/` |
| 65 | Kontrabon & 3-Stage Giro Mundur (`Track 7B-1`, `G9` Wave 1) | `docs/user-guide-kontrabon-giro.md` | ✅ Implemented (`v2.3.0`) | `kontrabons`/`kontrabon_items`, `post_dated_checks`/`post_dated_check_allocations`/`post_dated_check_journals`, akun non-kas `11150`/`21170`, `routes/api/kontrabon.php` + `post-dated-checks.php`, `/finance/kontrabon` & `/finance/post-dated-checks`, `DemoKontrabonGiroSeeder`, Pest `tests/Feature/Finance/` + E2E `tests/e2e/kontrabon-giro/` |
| 66 | SNAP BI, Peruri e-Meterai & Marketplace ATP Buffer (`Track 7B-2`, `G9` Wave 2) | `docs/user-guide-snap-bi.md`, `docs/user-guide-emeterai.md` | ✅ Implemented (`v2.3.0`; opsional & fail-closed) | `snap_bi_connections`/`snap_bi_webhook_events`, `emeterai_configs`/`document_stamps`/`document_stamp_journals`, `AvailableToPromiseCalculator` + `safety_buffer_qty`, `/snap-bi` & `/emeterai`, webhook publik `POST /api/webhooks/snap-bi/{connection}/va-payment`, `DemoEmeteraiSeeder`, Pest `tests/Feature/Banking/` + `tests/Feature/Emeterai/` + E2E `snap-bi`/`emeterai`/`marketplace` |
| 67 | Offline RF WMS PWA & Scoped Integration Platform (`Track 7C`, `G12` Wave 1) | `docs/user-guide-wms-rf-offline.md` | ✅ Implemented (`v2.3.0`) | `wms_pick_reservations`/`wms_offline_scan_operations`, `stock_movements.movement_type` `VARCHAR(40)`, `routes/api/wms-offline-scans.php`, `/wms/rf-scanner`, OpenAPI 3.1 `GET /api/api-keys/openapi.json` + tab kontrak `/admin/api-keys`, E2E `tests/e2e/wms/wms-offline-rf.spec.ts` |
| 68 | On-Premise AI OCR, 3-Way Match & Anomaly Guard (`Track 8A`, `G11`) | `docs/user-guide-accounts-payable.md`, `docs/user-guide-anomaly-alerts.md` | ✅ Implemented (`v2.4.0`) | `supplier_bill_ocr_jobs`, `three_way_match_policies`, `supplier_bill_match_exceptions`, `financial_anomaly_alerts`; `routes/api/ap-ocr.php`, `three-way-match.php`, `anomaly-alerts.php`; `/supplier-bills` (dialog OCR & 3-way match), `/anomaly-alerts`; `anomaly-guard:scan` harian; Pest `tests/Feature/ApOcr/`, `ThreeWayMatch/`, `AnomalyGuard/`; E2E `tests/e2e/supplier-bills/ocr-three-way-match.spec.ts` & `tests/e2e/anomaly-alerts/anomaly-alerts.spec.ts` |
| 69 | Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (`Track 8B`, `G10`) | `docs/user-guide-bpa-rules.md`, `docs/user-guide-custom-fields-pivot.md` | ✅ Implemented (`v2.4.0`) | `bpa_rules`/`bpa_rule_executions`, `pivot_report_schedules`/`pivot_report_deliveries`, `ErpDomainEvent`, `BpaConditionEvaluator`/`BpaActionExecutor`/`EvaluateBpaRulesJob`, `DeliverScheduledPivotReportService`; `routes/api/bpa-rules.php`, `pivot-bi.php` (schedules); `/bpa-rules`, panel jadwal `/reports/pivot-builder`; `pivot-bi:dispatch-scheduled` tiap 15 menit; Pest `tests/Feature/Bpa/`, `CustomFields/CustomFieldsV2EngineTest.php`, `Pivot/ScheduledPivotBiTest.php`; E2E `tests/e2e/bpa-rules/bpa-rules.spec.ts`, `tests/e2e/custom-fields/custom-fields-v2.spec.ts`, `tests/e2e/pivot-bi/pivot-schedules.spec.ts` |
| 70 | Parallel Multi-Book & Multi-Book Bridge (`Track 9A`, `G7`) | `docs/user-guide-accounting-books.md` | ✅ Implemented (`v3.0.0`) | `accounting_books`, `book_code` pada `journal_entries`/`period_closings`/`account_balances`/`consolidation_runs`, `BookQueryScope`, izin `accounting_book*`; `routes/api/accounting-books.php` (+ `bridge-report`), `/accounting-books`; `AccountingBookController`, `AccountingBook::ensureStatutory()`, isolasi `FinancialReportService`/konsolidasi/penutupan periode; `DemoAccountingBooksSeeder`; Pest `tests/Feature/AccountingBooks/` + E2E `tests/e2e/accounting-books/accounting-books.spec.ts` |
| 71 | Intercompany Unrealized Inventory Profit Elimination (`Track 9A`, `G7`) | `docs/user-guide-multi-entity-consolidation.md` | ✅ Implemented (`v3.0.0`) | `intercompany_inventory_lot_ledgers`, `IcInventoryProfitEliminator` BCMath (downstream/upstream/lateral, jurnal `51950`/`11300` tahun berjalan dan `32000`/`34000`/`11300` carryover), `routes/api/ic-inventory-eliminations.php`, integrasi `ConsolidationReportService` + tipe `auto_ic_unrealized_inventory`; izin `ic_inventory_elimination*`; Pest `tests/Feature/IcInventoryEliminations/` & `tests/Feature/Consolidation/MultiBookAndIcInventoryProfitTest.php` |
| 72 | PSAK 73 / IFRS 16 Leases (`Track 9A`, `G7`) | `docs/user-guide-leases.md` | ✅ Implemented (`v3.0.0`) | `lease_contracts`/`lease_schedules`/`lease_schedule_journals`, `LeasePresentValueCalculator` BCMath (`arrears`/`advance`, IDC/restorasi, PSAK 10, exempt short-term/low-value), `PostLeaseCommencementAction`/`PostLeasePeriodicAccrualAction`/`RemeasureLeaseContractAction`, akun COA `12500`/`12510`/`22500`, `routes/api/leases.php`, `/leases`; `DemoPsak73LeasesSeeder`; Pest `tests/Feature/Leases/` + E2E `tests/e2e/leases/leases.spec.ts` |
| 73 | Finite Capacity Scheduling / CRP (`Track 9B`, `G12`) | `docs/user-guide-finite-crp.md` | ✅ Implemented (`v3.0.0`) | `work_center_schedule_runs`/`work_center_scheduled_operations`, `FiniteCapacitySchedulerService` (forward finite loading EDD, horizon ≤366 hari, segmen harian, BCMath), izin `finite_crp*`; `routes/api/finite-crp.php`, `/finite-crp`; `DemoFiniteCrpSeeder`; Pest `tests/Feature/FiniteCrp/` + E2E `tests/e2e/finite-crp/finite-crp.spec.ts` |
| 74 | Process Manufacturing Co-Product/By-Product & Joint Cost (`Track 9B`, `G12`) | `docs/user-guide-advanced-manufacturing.md` | ✅ Implemented (`v3.0.0`) | `bom_version_outputs`/`production_order_outputs` (role `primary`/`co_product`/`by_product`; metode `nrv`/`weight`/`fixed_percent`/`by_product_credit`), `JointCostAllocationService` BCMath, `routes/api/manufacturing-outputs.php`, `JointOutputsPanel`; `DemoProcessMfgOutputsSeeder`; Pest `tests/Feature/Manufacturing/JointCostAllocationAndOutputsTest.php` + E2E `tests/e2e/manufacturing/co-by-products.spec.ts` |
| 75 | PLM Engineering Change Orders (`Track 9B`, `G12`) | `docs/user-guide-plm-eco.md` | ✅ Implemented (`v3.0.0`) | `engineering_change_orders`/`engineering_change_order_impacts`, `ApplyEngineeringChangeOrderAction` (transisi BOM atomik, guard tanggal efektif/siklus BOM, dampak order berjalan, event `plm_eco.applied` after commit), izin `plm_eco*`; `routes/api/plm-eco.php`, `/plm-eco`; `DemoMesAndEcoSeeder`; Pest `tests/Feature/PlmEco/` + E2E `tests/e2e/plm-eco/plm-eco.spec.ts` |
| 76 | Shop-Floor Tablet MES (`Track 9B`, `G12`) | `docs/user-guide-mes.md` | ✅ Implemented (`v3.0.0`) | `mes_work_sessions`/`mes_operation_logs` (unik `(company_id, client_event_uuid)` + `payload_hash`), `RecordMesOperationEventAction` idempoten (7 tipe event, scan lot GS1-128 AI `10`, delegasi `CompleteProductionOrderAction`), izin `mes*`; `routes/api/mes.php`, `/mes` (target sentuh ≥56px); `DemoMesAndEcoSeeder`; Pest `tests/Feature/Mes/` + E2E `tests/e2e/mes/mes.spec.ts` |
| 77 | 50M-Row GL Scale & Keyset Cursor (`Track 9C`, `G8`) | `docs/operations/scale-50m-architecture.md` | ✅ Implemented (`v3.0.0`) | Indeks covering `jel_entry_branch_acct_dc_cov_idx`/`jel_acct_entry_id_branch_dc_cov_idx`/`sm_company_prod_date_id_cursor_idx`, kolom rollup `account_balances`, `GlPeriodicBalanceRollupService` + invalidasi `ReopenPeriodAction`, `routes/api/gl-scale.php` (cursor 3-tuple tanpa `OFFSET`), `erp:scale-benchmark` read-only; Pest `tests/Feature/Scale/` |
| 78 | OpenTelemetry Observability (`Track 9C`, `D8`) | `docs/operations/opentelemetry-observability.md` | ✅ Implemented (`v3.0.0`; opsional & fail-closed) | `config/opentelemetry.php` (default `OTEL_ENABLED=false`), `TelemetrySpanContext`/`OtlpJsonExporter`/`TelemetryRedactor`/`OtlpRequestMiddleware` scoped Octane-safe, `OnPremiseEndpointUrlGuard`, `GET /api/telemetry-status` (izin `system_health`), kartu **OpenTelemetry Observability** di `/system-health`; Pest `tests/Feature/Telemetry/` & `tests/Feature/TelemetryStatus/` |
| 79 | Big-4 SOX/ITGC Audit Evidence Packages (`Track 9C`, `D8`) | `docs/user-guide-itgc-audit.md` | ✅ Implemented (`v3.0.0`) | `itgc_audit_packages` (ULID, `manifest_sha256`, arsip ZIP privat), `ItgcAuditPackageGenerator` 5 kontrol (`AC-01`, `AC-02`, `CM-01`, `OP-01`, `BC-01`) + `manifest.json`, izin `itgc_audit*`; `routes/api/itgc-audit.php` (generate/download/destroy ULID), `/itgc-audit`; `DemoItgcAuditSeeder`; Pest `tests/Feature/ItgcAudit/` + E2E `tests/e2e/itgc-audit/itgc-audit.spec.ts` |

---

## Detail per Module

### ✅ Products / Categories / Units (Core V2 Implemented)

**Design doc:** `00_products_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ V2 | `2026_01_29_114411` — `114413`, align V2 (`2026_05_02_000001`), dan `2026_05_24_000929_drop_product_stocks_table.php` (men-drop `product_stocks`) |
| Model | ✅ V2 | `Product`, `ProductCategory`, `Unit` (plus model skema V2 pendukung `ProductDependency`, `ProductionOrderItem`, `SubscriptionBillingRecord`) |
| Controller | ✅ | `ProductController`, `ProductCategoryController`, `UnitController` |
| Frontend | ✅ V2 | `pages/products/`, `pages/product-categories/`, `pages/units/` |
| Factory | ✅ V2 | `ProductFactory`, `ProductCategoryFactory`, `UnitFactory` aligned to V2 schema |
| Tests | ✅ V2 | 54 Pest tests passed, E2E helpers aligned |
| Seeder | ✅ V2 | `ProductCategorySeeder`, `UnitSeeder`, `ProductSampleDataSeeder` |

**Resolved gap:**
- `product_stocks.branch_id -> warehouse_id` sudah **✅ Resolved / Superseded** — tabel `product_stocks` telah di-drop di `2026_05_24_000929_drop_product_stocks_table.php` dan digantikan oleh `stock_movements` berbasis `warehouse_id`.

---

### ✅ Products V2: Pricing, BOM, Production Orders & Subscriptions (Implemented)

**Design doc:** `00_products_design.md`
**Roadmap & Blueprint:** [module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) & [phase-1b-o2c-pricing-blueprint.md](../roadmap/phase-1b-o2c-pricing-blueprint.md)

Kelima entitas yang pada baseline `v1.4.0` (`HEAD a57cc6bc`) masih berstatus `🔨 Partial` (DB schema & model saja, `0` Controller/Route/UI) kini seluruhnya **`✅ Implemented`** pada `v1.8.0`:

| Model | Fase / Track | Controller | Route API | UI (`resources/js/pages/`) |
|-------|--------------|------------|-----------|----------------------------|
| `ProductPrice` | Phase 1 Track 1B | `ProductPriceController` | `routes/api/product-prices.php` | `product-prices/` |
| `BillOfMaterial` (+ `BomHeader`, `BomVersion`) | Phase 4B | `Manufacturing/BillOfMaterialController` | `routes/api/manufacturing.php` | `boms/` |
| `ProductionOrder` | Phase 4B | `Manufacturing/ProductionOrderController` | `routes/api/manufacturing.php` | `production-orders/` |
| `SubscriptionPlan` | Phase 4A | `Subscriptions/SubscriptionPlanController` | `routes/api/subscriptions.php` | `subscriptions/plans/` |
| `CustomerSubscription` | Phase 4A | `Subscriptions/CustomerSubscriptionController` | `routes/api/subscriptions.php` | `subscriptions/` |

---

### ✅ Company (Multi-Entity Master)

**Roadmap:** [module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) (Phase 4D — Multi-Entity Consolidation)

| Layer | Status | Details |
|-------|--------|---------|
| Migration | ✅ | `database/migrations/2026_07_10_000000_create_companies_table.php` + ekstensi Phase 4D |
| Model | ✅ | `app/Models/Company.php` (ULID route key), dipakai oleh `Branch`, `Employment`, `VehicleLoan`, `EmployeeImport`, serta modul konsolidasi |
| Controller / Route / UI | ✅ | `CompanyController`, `routes/api/companies.php`, `pages/companies/`; konsolidasi di `Consolidation/`, `Intercompany/` |

---

### ✅ Modul Phase 1–4 (`v1.8.0`)

Rincian ringkas modul 39–50 pada tabel *Status Ringkas*. Seluruh `92/92` PR atomik Phase 1–4 sudah ter-merge ke `main`.

| Phase | Modul | Status |
|-------|-------|--------|
| 1A | Tax Engine & Coretax (`16/16` PR Phase 1 bersama 1B) | ✅ Implemented |
| 1B | Sales O2C & Document Sequences | ✅ Implemented |
| 2A | Multi-Currency FX (`23/23` PR Phase 2 bersama 2B–2D) | ✅ Implemented |
| 2B | Advanced WMS (Lot/Serial, Landed Cost, Reorder Point) | ✅ Implemented |
| 2C | CRM | ✅ Implemented |
| 3A | HRM, Payroll & ESS (`19/19` PR Phase 3 bersama 3B) | ✅ Implemented |
| 3B | Treasury & Expense Management | ✅ Implemented |
| 4A | Subscriptions & Recurring Billing (`34/34` PR Phase 4 bersama 4B–4E) | ✅ Implemented |
| 4B | Manufacturing & MRP | ✅ Implemented |
| 4C | Project Accounting & PSA | ✅ Implemented |
| 4D | Multi-Entity Consolidation | ✅ Implemented |
| 4E | Webhooks & Scoped API Keys | ✅ Implemented |

---

### ✅ Track Pascabiruprint (`main @ b7dedd6e`)

Track berikut sudah ter-merge ke `main` dan menambah `17` tabel baru (total tabel aktif `201 → 218` pada metode
`Schema::getTableListing()` yang sama dengan `v1.8.0`, atau `200 → 217` pada MariaDB bersih tanpa `sqlite_sequence`;
tanpa tabel di-drop pada rentang `6c6c7993..b7dedd6e`):

| Track | PR | Cakupan | Status |
|-------|----|---------|--------|
| `BHC-PR1..7` | #1198, #1205, #1214, #1220, #1226 (`BHC-PR5` + `BHC-PR6`), #1230 | Business Health Check 6 dimensi/24 indikator, profil industri, rekomendasi prioritas, ekspor PDF direksi (`BHC-PR5` zero-PII AI enricher digabung ke #1226) | ✅ `7/7` cakupan (`6` PR) |
| `T5B-PG-PR1..7` | #1199, #1204, #1207, #1209, #1213, #1218, #1228 | Adapter payment gateway opsional Xendit & Duitku, VA/QRIS, webhook bertanda tangan, MDR `52210` via kliring `11130` | ✅ `7/7` merged |
| `T5A-PR1..12` | #1197, #1221, #1233, #1235, #1237, #1239, #1240, #1243, #1245, #1247, #1266, #1279, #1280, #1298, #1306 | URL publik ULID untuk `52` model legacy ber-route API (Wave 1 dipecah 4 PR `#1221, #1233, #1235, #1237`; Wave 4 dipecah 3 PR `#1279, #1280, #1298`; +1 fix uji `#1266`) | ✅ `12/12` slot (`15` PR) |
| `T5D-PR1..6` | #1201, #1216, #1287, #1288, #1289, #1290, #1291 | Blueprint HA multi-node, replika baca, dual-bucket MinIO (`T5D-PR3` dipecah `#1201` + `#1216`), E2E Octane multi-node, ISO 27001, runbook DR teruji | ✅ `6/6` item (`7` PR) |
| `T5B-PR1` | #1297 | Identitas portal pelanggan/pemasok (`PortalAccount`) | ✅ merged |
| `T5B-PR10` | #1313 | Bank H2H AP Disbursement Batch (maker-checker, checksum SHA-256, disk privat) | ✅ merged |
| `T6C-POS-PR1..14` | #1249, #1251, #1253, #1254, #1257, #1258, #1264 (`PR7+PR8`), #1267, #1269, #1272, #1273, #1274, #1275 | Backend POS `/api/pos/v1`, 10 tabel POS, kliring `21160`, Digunggung/B2B CoreTax, back-office & E2E (`T6C-POS-PR7` digabung ke #1264); klien Flutter fork `gmedia/erp-pos-client` PR #1–#6 | ✅ `14/14` cakupan (`13` PR) |

**Tabel baru (17):** `business_health_checks`, `payment_gateway_configs`, `payment_intents`,
`payment_webhook_events`, `portal_accounts`, `ap_disbursement_batches`, `ap_disbursement_batch_items`,
`pos_terminals`, `pos_auth_sessions`, `pos_shifts`, `pos_orders`, `pos_order_items`, `pos_payments`,
`pos_refunds`, `pos_refund_items`, `pos_cash_movements`, `pos_stock_variances`.

---

### ✅ Track 6C — CRM Omnichannel, Field Sales GPS Check-in & Marketplace (`v2.1.0`)

**Status:** `v2.1.0` (2026-12-15, issue [#1480](https://github.com/gmedia/erp/issues/1480)); seluruh `12/12` PR Track 6C CRM/Field Sales/Marketplace ter-merge. POS ritel native (`T6C-POS-PR1..14`) sudah dirilis di `v1.9.0`.

| Track / PR | PR GitHub | Cakupan | Status |
|---|---|---|---|
| `T6C-CRM-PR1..4` | #1464, #1465, #1466, #1468 | Omnichannel channels/conversations/messages (`ulid`), adapter WhatsApp Cloud & Email, `PiiPseudonymizer`, API inbox + webhook publik, UI `/crm/inbox` & `/settings/omnichannel-channels`; panduan [user-guide-crm.md](../user-guide-crm.md) | ✅ `4/4` merged |
| `T6C-FS-PR1..4` | #1467, #1469, #1473, #1475 | `field_sales_visits` + `field_sales_visit_photos` (`ulid`), check-in/check-out GPS, consent & retensi UU PDP, foto chunk upload privat, UI `/field-sales/visits`, `DemoFieldSalesSeeder`; panduan [user-guide-field-sales.md](../user-guide-field-sales.md) | ✅ `4/4` merged |
| `T6C-MKT-PR1..4` | #1472, #1474, #1478, #1479 | `marketplace_connections`, `marketplace_product_mappings`, `marketplace_order_mappings`, `marketplace_sync_logs`, kontrak adapter, sinkron stok/harga/pesanan, webhook publik, UI `/marketplace/connections` & detail, `DemoMarketplaceSeeder`; panduan [user-guide-marketplace.md](../user-guide-marketplace.md) | ✅ `4/4` merged |

**Tabel baru (9):** `omnichannel_channels`, `omnichannel_conversations`, `omnichannel_messages`,
`field_sales_visits`, `field_sales_visit_photos`, `marketplace_connections`, `marketplace_product_mappings`,
`marketplace_order_mappings`, `marketplace_sync_logs`.

**Izin baru:** `omnichannel_inbox` (+ `.create|edit|delete`), `field_sales_visit` (+ `.create|edit|delete`),
`marketplace_connection` (+ `.create|edit|delete|sync`).

**Rute & UI:** `routes/api/omnichannel.php`, `routes/api/omnichannel-webhooks.php`, `routes/api/field-sales.php`,
`routes/api/marketplace.php`, `routes/api/marketplace-webhooks.php`; halaman
`resources/js/pages/crm-inbox/`, `resources/js/pages/settings/omnichannel-channels.tsx`,
`resources/js/pages/field-sales/visits/`, `resources/js/pages/marketplace/connections/`.

**Tes:** Pest `tests/Feature/Crm/Omnichannel*` (9 berkas), `tests/Feature/FieldSales/` (5 berkas),
`tests/Feature/Marketplace/` (13 berkas); E2E `tests/e2e/crm/omnichannel-*.spec.ts`,
`tests/e2e/field-sales/field-sales-visits.spec.ts`, `tests/e2e/marketplace/`.

---

### ✅ Chart of Accounts & Journal

**Design doc:** `01_chart_of_accounts_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_01_30_000000_create_coa_tables.php`, `2026_05_11_000000_add_journal_type_and_source_to_journal_entries.php` |
| Model | ✅ | `FiscalYear`, `CoaVersion`, `Account`, `AccountMapping`, `JournalEntry`, `JournalEntryLine` |
| Controller | ✅ | `FiscalYearController`, `CoaVersionController`, `AccountController`, `AccountMappingController`, `JournalEntryController`, `PostingJournalController` |
| Frontend | ✅ | `pages/fiscal-years/`, `pages/coa-versions/`, `pages/accounts/`, `pages/account-mappings/`, `pages/journal-entries/`, `pages/posting-journals/` |
| Factory | ✅ | `FiscalYearFactory`, `CoaVersionFactory`, `AccountFactory`, `JournalEntryFactory`, `JournalEntryLineFactory` |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `CoaSeeder` |

**Known gaps vs design:**
- None identified *(kolom `journal_type` dan `source_type/source_id` pada `journal_entries` sudah terimplementasi via `database/migrations/2026_05_11_000000_add_journal_type_and_source_to_journal_entries.php` dan `app/Models/JournalEntry.php`, serta diisi aktif oleh `Post*JournalAction`)*

---

### ✅ Pipeline (State Machine)

**Design doc:** `10_pipeline_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_02_23_110100` — `2026_02_25_072653` (6 files) |
| Model | ✅ | `Pipeline`, `PipelineState`, `PipelineTransition`, `PipelineTransitionAction`, `PipelineEntityState`, `PipelineStateLog` |
| Controller | ✅ | `PipelineController`, `PipelineStateController`, `PipelineTransitionController`, `PipelineDashboardController`, `PipelineAuditTrailController`, `EntityStateController` |
| Frontend | ✅ | `pages/pipelines/`, `pages/pipeline-dashboard/`, `pages/pipeline-audit-trail/`, `pages/entity-state-actions/`, `pages/entity-state-timeline/` |
| Factory | ✅ | All pipeline-related factories exist |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `PipelineSampleDataSeeder` |

**Known gaps vs design:** None identified

---

### ✅ Approval System

**Design doc:** `11_approval_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_02_27_035612`, `2026_02_28_104540`, `2026_03_01_134121` — `2026_03_01_134127` |
| Model | ✅ | `ApprovalFlow`, `ApprovalFlowStep`, `ApprovalRequest`, `ApprovalRequestStep`, `ApprovalDelegation`, `ApprovalAuditLog` |
| Controller | ✅ | `ApprovalFlowController`, `ApprovalDelegationController`, `MyApprovalController`, `ApprovalMonitoringController`, `ApprovalAuditTrailController`, `EntityApprovalHistoryController` |
| Frontend | ✅ | `pages/approval-flows/`, `pages/approval-delegations/`, `pages/my-approvals/`, `pages/approval-monitoring/`, `pages/approval-audit-trail/`, `pages/approval-history/` |
| Factory | ✅ | All approval-related factories exist |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `ApprovalFlowSampleDataSeeder`, `ApprovalDelegationSampleDataSeeder` |

**Known gaps vs design:** None identified

---

### ✅ Asset Management

**Design doc:** `12_asset_management_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_02_03_000000_create_asset_management_tables.php`, `2026_02_08_061342`, `2026_02_21_072846` |
| Model | ✅ | `AssetCategory`, `AssetModel`, `AssetLocation`, `Asset`, `AssetMovement`, `AssetMaintenance`, `AssetStocktake`, `AssetStocktakeItem`, `AssetDepreciationRun`, `AssetDepreciationLine` |
| Controller | ✅ | `AssetCategoryController`, `AssetModelController`, `AssetLocationController`, `AssetController`, `AssetMovementController`, `AssetMaintenanceController`, `AssetStocktakeController`, `AssetStocktakeItemController`, `AssetDepreciationRunController`, `AssetDashboardController`, `AssetReportController`, `AssetStocktakeVarianceController`, `BookValueDepreciationReportController`, `MaintenanceCostReportController` |
| Frontend | ✅ | `pages/asset-categories/`, `pages/asset-models/`, `pages/asset-locations/`, `pages/assets/`, `pages/asset-movements/`, `pages/asset-maintenances/`, `pages/asset-stocktakes/`, `pages/asset-depreciation-runs/`, `pages/asset-dashboard/`, `pages/asset-reports/` |
| Factory | ✅ | All asset-related factories exist |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `AssetCategorySeeder`, `AssetSampleDataSeeder` |

**Known gaps vs design:** None identified

---

### ✅ Purchasing (PR/PO/GR/SR)

**Design doc:** `13_purchasing_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_03_05_150000` — `2026_03_06_010100` (8 files), `2026_05_23_131914_add_journal_entry_id_to_goods_receipts_and_supplier_returns.php` |
| Model | ✅ | `PurchaseRequest`, `PurchaseRequestItem`, `PurchaseOrder`, `PurchaseOrderItem`, `GoodsReceipt`, `GoodsReceiptItem`, `SupplierReturn`, `SupplierReturnItem` |
| Controller | ✅ | `PurchaseRequestController`, `PurchaseOrderController`, `GoodsReceiptController`, `SupplierReturnController`, `PurchaseOrderStatusReportController`, `PurchaseHistoryReportController`, `GoodsReceiptReportController` |
| Frontend | ✅ | `pages/purchase-requests/`, `pages/purchase-orders/`, `pages/goods-receipts/`, `pages/supplier-returns/` |
| Factory | ✅ | All purchasing-related factories exist |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `PurchasingSampleDataSeeder` |

**Known gaps vs design:**
- `document_sequences` table: **✅ Resolved** (`2026_12_10_000010_create_document_sequences_table.php`, model `DocumentSequence`, `routes/api/document-sequences.php`; Phase 1B — lihat [phase-1b-o2c-pricing-blueprint.md](../roadmap/phase-1b-o2c-pricing-blueprint.md)).
- Integrasi akuntansi (`journal_entry_id` di GR/SR): **✅ Resolved** (nullable FK `nullOnDelete()` hadir di `goods_receipts` & `supplier_returns` via `2026_05_23_131914` serta model `GoodsReceipt` & `SupplierReturn`).

---

### ✅ Inventory (Warehouse/Transfer/Opname/Adjustment)

**Design doc:** `14_inventory_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_02_25_000000` (warehouses), `2026_02_25_010000-010001` (transfers), `2026_02_26_000000-000001` (stocktakes), `2026_02_27_050000-050001` (adjustments), `2026_03_03_000000` (stock_movements), `2026_02_27_042222` (warehouse branch/code), `2026_05_24_000929` (drop `product_stocks`), `2026_11_23_100000-100100` (`source_line_id` & reversal types), `2026_11_23_110000` (`journal_entry_id` on `stock_transfers`) |
| Model | ✅ | `Warehouse`, `StockTransfer`, `StockTransferItem`, `InventoryStocktake`, `InventoryStocktakeItem`, `StockAdjustment`, `StockAdjustmentItem`, `StockMovement` |
| Controller | ✅ | `WarehouseController`, `StockTransferController`, `StockTransferItemController`, `InventoryStocktakeController`, `InventoryStocktakeItemController`, `StockAdjustmentController`, `StockAdjustmentItemController`, `StockMovementController`, `StockMonitorController`, `InventoryValuationReportController`, `StockMovementReportController`, `InventoryStocktakeVarianceReportController`, `StockAdjustmentReportController` |
| Frontend | ✅ | `pages/warehouses/`, `pages/stock-transfers/`, `pages/inventory-stocktakes/`, `pages/stock-adjustments/`, `pages/stock-movements/`, `pages/stock-monitor/` |
| Factory | ✅ | All inventory-related factories exist |
| Tests | ✅ | Feature, Unit, E2E directories exist |
| Seeder | ✅ | `WarehouseSeeder`, `StockTransferSampleDataSeeder`, `InventoryStocktakeSampleDataSeeder`, `StockAdjustmentSampleDataSeeder`, `StockMovementSampleDataSeeder` |

**Resolved gaps vs design:**
- `product_stocks.branch_id -> warehouse_id`: **✅ Resolved / Superseded** (`product_stocks` di-drop di `2026_05_24_000929`; `stock_movements` melacak `warehouse_id`, `balance_after`, `average_cost_after` pada 15 `movement_type` enum).
- Integrasi akuntansi (`journal_entry_id` di `stock_adjustments` & `stock_transfers`): **✅ Resolved** (nullable FK `nullOnDelete()` hadir di tabel & model `StockAdjustment` dan `StockTransfer`).

---

### ✅ Accounts Payable

**Design doc:** `15_accounts_payable_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_05_10_000000` — `2026_05_10_000300` (4 files) |
| Model | ✅ | `SupplierBill`, `SupplierBillItem`, `ApPayment`, `ApPaymentAllocation` |
| Controller | ✅ | `SupplierBillController`, `ApPaymentController`, `ApAgingReportController`, `ApOutstandingReportController`, `ApPaymentHistoryReportController` |
| Actions | ✅ | `PostSupplierBillJournalAction`, `PostApPaymentJournalAction` (via `ResolveControlAccountAction` & `AccountMapping`) |
| Frontend | ✅ | `pages/supplier-bills/`, `pages/ap-payments/`, `pages/reports/ap-aging-report/`, `pages/reports/ap-outstanding-report/`, `pages/reports/ap-payment-history-report/` |
| Factory | ✅ | `SupplierBillFactory`, `SupplierBillItemFactory`, `ApPaymentFactory`, `ApPaymentAllocationFactory` |
| Tests | ✅ | 31 Pest tests passed (180 assertions) + `ApJournalPostingTest` |
| Seeder | ✅ | Pipeline: `supplier_bill_lifecycle` (7 states, 10 transitions), `ap_payment_lifecycle` (6 states, 7 transitions) |

**Dependencies:** COA (✅), Purchasing (✅), Suppliers (✅)

**Known gaps vs design:**
- Journal auto-posting: **✅ Resolved** (`PostSupplierBillJournalAction`, `PostApPaymentJournalAction`); memposting `line_total` (termasuk `tax_percent`) ke akun item / GR-IR + `51000` price variance terhadap kontrol AP `21100`. Pemisahan baris jurnal PPN/PPh (dual-mode) sudah diimplementasikan di Phase 1 Track 1A ([module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) & [phase-1a-tax-coretax-blueprint.md](../roadmap/phase-1a-tax-coretax-blueprint.md)).
- Three-way matching (PO ↔ GR ↔ Bill) belum diimplementasi (opsional per design doc)
- Overdue detection menggunakan computed on-the-fly (bukan scheduler)

---

### ✅ Accounts Receivable

**Design doc:** `16_accounts_receivable_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_05_10_100000` — `2026_05_10_100300` (4 files) |
| Model | ✅ | `CustomerInvoice`, `CustomerInvoiceItem`, `ArReceipt`, `ArReceiptAllocation`, `CreditNote`, `CreditNoteItem` |
| Controller | ✅ | `CustomerInvoiceController`, `ArReceiptController`, `CreditNoteController`, `ArAgingReportController`, `ArOutstandingReportController`, `ArReceiptHistoryReportController` |
| Actions | ✅ | `PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction` (via `ResolveControlAccountAction` & `AccountMapping`) |
| Frontend | ✅ | `pages/customer-invoices/`, `pages/ar-receipts/`, `pages/credit-notes/`, `pages/reports/ar-aging-report/`, `pages/reports/ar-outstanding-report/`, `pages/reports/ar-receipt-history-report/` |
| Factory | ✅ | `CustomerInvoiceFactory`, `CustomerInvoiceItemFactory`, `ArReceiptFactory`, `ArReceiptAllocationFactory`, `CreditNoteFactory`, `CreditNoteItemFactory` |
| Tests | ✅ | 39 Pest tests passed, 27 E2E tests + `ArJournalPostingTest` |
| Seeder | ✅ | Pipeline: `customer_invoice_lifecycle`, `ar_receipt_lifecycle`, `credit_note_lifecycle` |

**Dependencies:** COA (✅), Customers (✅), Products (✅)

**Known gaps vs design:**
- Journal auto-posting: **✅ Resolved** (`PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction`); memposting `line_total` (termasuk `tax_percent`) terhadap kontrol AR `11200`. Pemisahan baris jurnal PPN/PPh (dual-mode) sudah diimplementasikan di Phase 1 Track 1A ([module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) & [phase-1a-tax-coretax-blueprint.md](../roadmap/phase-1a-tax-coretax-blueprint.md)).
- Overdue detection menggunakan computed on-the-fly (bukan scheduler)

---

### ✅ General Ledger (Extended)

**Design doc:** `17_general_ledger_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_05_11_000000` — `2026_05_11_000600` (7 files) |
| Model | ✅ | `AccountBalance`, `RecurringJournal`, `RecurringJournalLine`, `BankReconciliation`, `BankReconciliationItem`, `PeriodClosing` |
| Controller | ✅ | `RecurringJournalController`, `BankReconciliationController`, `PeriodClosingController`, `GeneralLedgerReportController`, `TrialBalanceReportController` |
| Frontend | ✅ | `pages/recurring-journals/`, `pages/bank-reconciliations/`, `pages/period-closings/`, `pages/reports/general-ledger/`, `pages/reports/trial-balance/` |
| Factory | ✅ | `AccountBalanceFactory`, `RecurringJournalFactory`, `RecurringJournalLineFactory`, `BankReconciliationFactory`, `BankReconciliationItemFactory`, `PeriodClosingFactory` |
| Tests | ✅ | 54 Pest tests passed (155 assertions) |
| Seeder | ✅ | `GlExtendedSampleDataSeeder` |

**Dependencies:** COA (✅), AP (✅), AR (✅)

**Known gaps vs design:**
- Recurring journal scheduler (auto-execution via cron) not yet implemented — manual execute action available
- Bank reconciliation CSV/Excel import for bank statements not yet implemented
- Journal auto-posting integration from AP/AR modules: **✅ Resolved** (lihat `Post*JournalAction` di AP/AR)

**Note:** Sebagian fitur GL dasar (journal entries, posting) sudah ada di COA module. Dokumen ini menambahkan fitur lanjutan.

---

### ✅ Financial Reports

**Design doc:** `18_financial_reports_design.md`

| Layer | Status | Files |
|-------|--------|-------|
| Migration | ✅ | `2026_05_13_000100_create_report_configurations_table.php`, `2026_05_13_000200_create_report_sections_table.php` |
| Model | ✅ | `ReportConfiguration`, `ReportSection` |
| Controller | ✅ | `ReportConfigurationController`, `ReportController` (extended with `configuration` payload) |
| Frontend | ✅ | `pages/report-configurations/`, `components/report-configurations/` (Columns, Filters, Form with `useFieldArray`, ViewModal) |
| Factory | ✅ | `ReportConfigurationFactory`, `ReportSectionFactory` |
| Tests | ✅ | 36 Pest financial-reports, 12 Pest reports, 7 E2E `report-configurations` |
| Seeder | ✅ | `ReportConfigurationSeeder` (4 default configs: balance_sheet 15, income_statement 16, cash_flow 13, trial_balance 2 sections) |

**Dependencies:** GL Extended (✅), AP (✅), AR (✅) — all prerequisites merged (PR #10, #11, #12, #13).

**Known gaps vs design:**
- Layout binding to actual GL/AP/AR balances dilakukan via existing `ReportController` actions; konfigurasi saat ini fokus pada struktur sections (ordering, sign_convention, formula). Render engine yang membaca formula expression untuk komputasi advanced belum diimplementasi (current behavior: section metadata + balance lookup by account code).

---

### ✅ Asisten AI (F0 + F1 + F2) & Modul Baru sejak 2026-11-28

| Module | Design / Guide Doc | Key Artifacts | Status |
|--------|--------------------|---------------|--------|
| Asisten AI (F0 + F1 + F2) | `docs/ai-assistant-design.md` | `routes/api/assistant.php`, 73 files di `app/Services/Assistant/` (Orchestrator, StreamBuffer, Guard `TurnLock`/`UsageTracker`, Knowledge `GuideParser`/`KnowledgeSearch`, LLM `OpenAiCompatibleClient`/`FakeLlmClient`/`AssistantUrlGuard`, Evaluation `GoldenSetEvaluator`, `PersonPseudonymizer`, 25 tools: 21 read-only F1 + 4 draft actions F2 `DraftVehicleLoanTool`/`DraftPurchaseRequestTool`/`DraftSalesQuotationTool`/`DraftSalesOrderTool`, SSE streaming via `AssistantSseStreamResponder`), `app/Http/Controllers/Assistant/`, `resources/js/pages/assistant/` (user chat `AssistantChatPanel`, guide-only O2, & admin usage statistics `AssistantUsagePanel` gated `assistant.admin`), serta `resources/js/pages/admin-settings/` via `AssistantSettingsSection` & `AssistantConnectionTestPanel` (admin connection & chat test UI via `POST admin-settings/test-assistant` & `POST admin-settings/test-assistant-chat` di `routes/api/admin-settings.php` & `AdminSettingController`) | ✅ Implemented |
| Inter-Branch Clearing (`1999-IBC`) | `docs/user-guide-inter-branch-clearing.md` | Per-line `branch_id` pada baris jurnal; multi-branch journal entry otomatis menyisipkan baris balancing Due From (asset) / Due To (liability) via akun kliring `1999-IBC` | ✅ Implemented |
| Currency Policy (IDR-Only Enforcement) | `docs/user-guide-multi-currency.md` | Baseline `v1.4.0`: IDR-only pada PO, Supplier Bill, Customer Invoice, AP Payment, AR Receipt, dan Asset. Digantikan Multi-Currency FX Phase 2A (`H3-Wave2`; modul 41) pada `v1.8.0` | ✅ Implemented (superseded oleh FX) |
| Chunked Uploads | — | `routes/api/uploads.php`, `app/Models/ChunkedUpload.php` (#813; `POST /`, `GET {upload}`, `PUT {upload}/chunks/{index}`, `POST {upload}/complete`; status `uploading`/`completed`/`used`) | ✅ Implemented |
| Mobile App (Capacitor Android Multi-Company Build) | `docs/mobile-multi-company-build.md`, `docs/capacitor-mobile-implementation-plan.md` | Capacitor v8 Android-first plan (v3.6) & panduan build multi-company netral (`<MOBILE_APP_ID_PREFIX>.app_<company_slug>`, Firebase/FCM build-time injection, default template `com.example.erp`) | ✅ Implemented |

---

### ✅ Track 9A–9C — Enterprise Group Accounting, Advanced Shop-Floor & Skala 50 Juta Baris (`v3.0.0`)

Rilis `v3.0.0` (issue [#1733](https://github.com/gmedia/erp/issues/1733)) menambahkan `14` tabel baru (`302` tabel aktif), `15` migrasi `2027_05_*`, `6` menu (`207`), `32` izin (`635`), dan `6` panduan (`97`). Seluruh migrasi aditif dan non-destruktif.

#### ✅ Track 9A — Enterprise Group Accounting (`G7`)

| Module | Layer | Files / Artifacts | Status |
|--------|-------|-------------------|--------|
| Parallel Multi-Book & Bridge | Migration | `2027_05_10_000100_create_accounting_books_and_add_book_code_columns.php` — `accounting_books`; `book_code` pada `journal_entries`, `period_closings`, `account_balances`, `consolidation_runs`; unique per buku; pelebaran `consolidation_eliminations.elimination_type` (`VARCHAR(48)`); izin `accounting_book*` | ✅ |
| | Model / Support | `AccountingBook` (ULID; `CODE_STATUTORY`/`CODE_IFRS`/`CODE_TAX`, mode `leading`/`extension`/`standalone`), `BookQueryScope` (fast-path `STATUTORY`, extension base+layer, standalone layer, fail-closed) | ✅ |
| | Controller / Route | `AccountingBookController`; `routes/api/accounting-books.php` (CRUD ULID + `GET /api/accounting-books/bridge-report`) | ✅ |
| | Frontend / Guide | `resources/js/pages/accounting-books/index.tsx` (tab Buku & Bridge Comparison), menu `accounting-books.php` (ikon `BookOpen`), [user-guide-accounting-books.md](../user-guide-accounting-books.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/accounting-books.php`; `tests/Feature/AccountingBooks/` (4 berkas); E2E `tests/e2e/accounting-books/accounting-books.spec.ts` | ✅ |
| IC Unrealized Inventory Elimination | Migration | `2027_05_12_000100_create_ic_inventory_lot_ledgers_table.php` (`intercompany_inventory_lot_ledgers`), `2027_05_12_000150_add_ic_inventory_eliminations_permissions.php` (`ic_inventory_elimination*`) | ✅ |
| | Model / Service | `IntercompanyInventoryLotLedger`, `IcInventoryProfitEliminator` BCMath (arah `downstream`/`upstream`/`lateral`, NCI, jurnal `51950`/`11300` tahun berjalan, `32000`/`34000`/`11300` carryover) | ✅ |
| | Controller / Route | `IcInventoryEliminationController`; `routes/api/ic-inventory-eliminations.php` (index/preview/show/store/update/destroy ULID) | ✅ |
| | Integrasi Konsolidasi | `ConsolidationRun.book_code`, `ConsolidationReportService`, `RunConsolidationAction`/`RecomputeConsolidationAction`/`ExportConsolidationAction`; `ConsolidationElimination::TYPE_AUTO_IC_UNREALIZED_INVENTORY` | ✅ |
| | Tests | `tests/Feature/IcInventoryEliminations/IcInventoryProfitEliminatorTest.php`, `tests/Feature/Consolidation/MultiBookAndIcInventoryProfitTest.php` | ✅ |
| PSAK 73 / IFRS 16 Leases | Migration | `2027_05_11_000100_create_leases_tables.php` (`lease_contracts`, `lease_schedules`, `lease_schedule_journals`), `2027_05_11_000150_add_leases_permissions.php` (`lease*`); COA `12500`/`12510`/`22500` di `CoaSeeder` | ✅ |
| | Model / Service | `LeaseContract`, `LeaseSchedule`, `LeaseScheduleJournal`, `LeasePresentValueCalculator` BCMath (`arrears`/`advance`, residual, IDC + restorasi, PSAK 10, exempt short-term/low-value) | ✅ |
| | Actions / Route | `PostLeaseCommencementAction`, `PostLeasePeriodicAccrualAction`, `RemeasureLeaseContractAction`, `HandlesLeasePosting`; `routes/api/leases.php` (preview/CRUD/commence/postSchedule/remeasure ULID) | ✅ |
| | Frontend / Guide | `resources/js/pages/leases/index.tsx`, menu `leases.php` (ikon `FileSignature`), [user-guide-leases.md](../user-guide-leases.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/psak73-leases.php`; `tests/Feature/Leases/` (3 berkas); E2E `tests/e2e/leases/leases.spec.ts` | ✅ |

#### ✅ Track 9B — Advanced Shop-Floor & Process Manufacturing (`G12`)

| Module | Layer | Files / Artifacts | Status |
|--------|-------|-------------------|--------|
| Finite Capacity Scheduling (CRP) | Migration | `2027_05_11_000200_create_finite_crp_tables.php` (`work_center_schedule_runs`, `work_center_scheduled_operations`), `2027_05_11_000250_add_finite_crp_permissions.php` (`finite_crp*`) | ✅ |
| | Model / Service | `WorkCenterScheduleRun`, `WorkCenterScheduledOperation`, `FiniteCapacitySchedulerService` (forward finite loading EDD, horizon maks. `366` hari, segmen harian, BCMath) | ✅ |
| | Controller / Route | `FiniteCrpController`; `routes/api/finite-crp.php` (index/simulate/show/apply/destroy ULID) | ✅ |
| | Frontend / Guide | `resources/js/pages/finite-crp/index.tsx`, menu `finite-crp.php` (ikon `CalendarClock`), [user-guide-finite-crp.md](../user-guide-finite-crp.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/finite-crp.php`; `tests/Feature/FiniteCrp/` (2 berkas); E2E `tests/e2e/finite-crp/finite-crp.spec.ts` | ✅ |
| Process Co/By-Product & Joint Cost | Migration | `2027_05_12_000200_create_process_mfg_outputs_tables.php` (`bom_version_outputs`, `production_order_outputs`) | ✅ |
| | Model / Service | `BomVersionOutput`, `ProductionOrderOutput`, `JointCostAllocationService` BCMath (by-product kredit NRV, alokasi `nrv`/`weight`/`fixed_percent`/`by_product_credit`, serapan selisih sen) | ✅ |
| | Controller / Route | `ManufacturingOutputController`; `routes/api/manufacturing-outputs.php` (output BOM versi/order + preview alokasi) | ✅ |
| | Frontend / Seeder | `resources/js/components/manufacturing/JointOutputsPanel.tsx`; `database/seeders/demo/process-mfg-outputs.php` | ✅ |
| | Tests | `tests/Feature/Manufacturing/JointCostAllocationAndOutputsTest.php`, `DemoProcessMfgOutputsSeederTest.php`; E2E `tests/e2e/manufacturing/co-by-products.spec.ts` | ✅ |
| PLM Engineering Change Orders | Migration | `2027_05_15_000100_create_plm_eco_tables.php` (`engineering_change_orders`, `engineering_change_order_impacts`), `2027_05_15_000150_add_plm_eco_permissions.php` (`plm_eco*`) | ✅ |
| | Model / Action | `EngineeringChangeOrder` (status `draft`/`submitted`/`approved`/`applied`/`rejected`; policy `keep_snapshot`/`hold_for_review`), `EngineeringChangeOrderImpact`, `ApplyEngineeringChangeOrderAction` (transisi BOM atomik, guard tanggal efektif/siklus BOM, event `plm_eco.applied` after commit) | ✅ |
| | Controller / Route | `PlmEcoController`; `routes/api/plm-eco.php` (CRUD, submit, approve, reject, apply ULID) | ✅ |
| | Frontend / Guide | `resources/js/pages/plm-eco/index.tsx`, menu `plm-eco.php` (ikon `GitCompareArrows`), [user-guide-plm-eco.md](../user-guide-plm-eco.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/mes-and-eco.php`; `tests/Feature/PlmEco/EngineeringChangeOrderTest.php`; E2E `tests/e2e/plm-eco/plm-eco.spec.ts` | ✅ |
| Shop-Floor Tablet MES | Migration | `2027_05_12_000300_create_mes_tables.php` (`mes_work_sessions`, `mes_operation_logs`), `2027_05_12_000350_add_mes_permissions.php` (`mes*`) | ✅ |
| | Model / Action | `MesWorkSession` (`active`/`paused`/`completed`), `MesOperationLog` (7 tipe event; unik `(company_id, client_event_uuid)` + `payload_hash`), `RecordMesOperationEventAction` idempoten (replay `200`/konflik `409`, GS1-128 AI `10` → `ProductLot`, delegasi `CompleteProductionOrderAction`) | ✅ |
| | Controller / Route | `MesController`; `routes/api/mes.php` (index/sessions/events/complete order) | ✅ |
| | Frontend / Guide | `resources/js/pages/mes/index.tsx` (1-tap, target sentuh ≥56px), menu `mes.php` (ikon `MonitorSmartphone`), [user-guide-mes.md](../user-guide-mes.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/mes-and-eco.php`; `tests/Feature/Mes/` (2 berkas); E2E `tests/e2e/mes/mes.spec.ts` | ✅ |

#### ✅ Track 9C — Skala 50 Juta Baris, OpenTelemetry & Paket Audit ITGC Big-4 (`G8` & `D8`)

| Module | Layer | Files / Artifacts | Status |
|--------|-------|-------------------|--------|
| 50M-Row GL Scale & Keyset Cursor | Migration | `2027_05_12_000400_add_gl_scale_covering_indexes_and_rollup_columns.php` — indeks `jel_entry_branch_acct_dc_cov_idx`, `jel_acct_entry_id_branch_dc_cov_idx`, `sm_company_prod_date_id_cursor_idx`; kolom rollup `account_balances` (`regular_debit_total`, `regular_credit_total`, `closing_debit_total`, `closing_credit_total`) | ✅ |
| | Service / Command | `GlPeriodicBalanceRollupService` (`rebuildPeriod`, `readClosedRangeTotals`, `invalidateForClosing` dipanggil `ReopenPeriodAction`); `RunScaleBenchmarkCommand` (`erp:scale-benchmark`, read-only, `--json`) | ✅ |
| | Controller / Route | `GlScaleCursorController`; `routes/api/gl-scale.php` (`GET /api/gl-scale/journal-lines` cursor 3-tuple, `GET /api/gl-scale/stock-movements` cursor 2-tuple, tanpa `OFFSET`) | ✅ |
| | Runbook / Tests | [docs/operations/scale-50m-architecture.md](../operations/scale-50m-architecture.md); `tests/Feature/Scale/` (2 berkas) | ✅ |
| OpenTelemetry Observability | Config / Support | `config/opentelemetry.php` (default `OTEL_ENABLED=false`), `TelemetrySpanContext`, `OtlpJsonExporter`, `TelemetryRedactor`, `OtlpRequestMiddleware`; bind `scoped` + reset lifecycle di `AppServiceProvider`; `OnPremiseEndpointUrlGuard`; ring buffer maks. `128` span; timeout clamp `0.5s`/`1.5s` | ✅ |
| | Controller / Route / UI | `TelemetryStatusController`; `routes/api/telemetry-status.php` (`GET /api/telemetry-status`, izin `system_health`, respons teredaksi); kartu **OpenTelemetry Observability** di `resources/js/pages/system-health/index.tsx` | ✅ |
| | Runbook / Tests | [docs/operations/opentelemetry-observability.md](../operations/opentelemetry-observability.md); `tests/Feature/Telemetry/OpenTelemetryExporterTest.php`, `tests/Feature/TelemetryStatus/TelemetryStatusApiTest.php` | ✅ |
| Big-4 SOX/ITGC Audit Packages | Migration | `2027_05_14_000100_create_itgc_audit_packages_table.php` (`itgc_audit_packages`), `2027_05_14_000150_add_itgc_audit_permissions.php` (`itgc_audit*`) | ✅ |
| | Model / Service | `ItgcAuditPackage` (ULID; `manifest_sha256`, arsip privat), `ItgcAuditPackageGenerator` 5 kontrol (`AC-01` akses/terminasi, `AC-02` SoD 5 aturan, `CM-01` integritas jurnal multi-buku/imutabilitas/sequence gap, `OP-01` period lock/cut-off, `BC-01` audit trail & system health) + `manifest.json` SHA-256 | ✅ |
| | Controller / Route | `ItgcAuditController`; `routes/api/itgc-audit.php` (index/show/generate/download/destroy ULID) | ✅ |
| | Frontend / Guide | `resources/js/pages/itgc-audit/index.tsx`, menu `itgc-audit.php` (ikon `ShieldCheck`), [user-guide-itgc-audit.md](../user-guide-itgc-audit.md) | ✅ |
| | Seeder / Tests | `database/seeders/demo/itgc-audit.php`; `tests/Feature/ItgcAudit/` (2 berkas); E2E `tests/e2e/itgc-audit/itgc-audit.spec.ts` | ✅ |

### ✅ Hardening Keamanan & Integritas `v3.0.1`

Rilis `v3.0.1` (issue [#1763](https://github.com/gmedia/erp/issues/1763)) menutup `23/23` temuan audit `v2.2.0..v3.0.0` (`22 CONFIRMED`, `1 DOWNGRADE`, `0 REJECTED`; laporan [audit/v2.3-v3.0-security-review-2026-12-19.md](../audit/v2.3-v3.0-security-review-2026-12-19.md)) dengan regression test di `tests/Feature/Security/`, `tests/Feature/Accounting/`, `tests/Feature/ThreeWayMatch/`, dan `tests/Feature/Emeterai/`. Menambah `1` migrasi aditif (`373` total) `2027_05_16_000100_scope_ic_inventory_lot_unique_by_parent_company.php` untuk unique lot IC per `parent_company_id`; tanpa route/model/menu/izin/panduan baru.

---

## Supporting Modules (Tidak Ada Design Doc Terpisah)

Modul-modul berikut sudah diimplementasi sebagai master data pendukung:

| Module | Migration | Model | Controller | Frontend | Tests |
|--------|-----------|-------|------------|----------|-------|
| Branches | ✅ | ✅ | ✅ | ✅ | ✅ |
| Company | ✅ | ✅ | ✅ | ✅ | ✅ |
| Departments | ✅ | ✅ | ✅ | ✅ | ✅ |
| Positions | ✅ | ✅ | ✅ | ✅ | ✅ |
| Employees | ✅ | ✅ | ✅ | ✅ | ✅ |
| Customers | ✅ | ✅ | ✅ | ✅ | ✅ |
| Customer Categories | ✅ | ✅ | ✅ | ✅ | ✅ |
| Suppliers | ✅ | ✅ | ✅ | ✅ | ✅ |
| Supplier Categories | ✅ | ✅ | ✅ | ✅ | ✅ |
| Permissions & Menus | ✅ | ✅ | ✅ | ✅ | ✅ |
| Users | ✅ | ✅ | ✅ | ✅ | ✅ |
| Settings | ✅ | ✅ | ✅ | ✅ | — |
| Vehicle Units | ✅ | ✅ | ✅ | ✅ (API master) | ✅ |
| Vehicle Drivers | ✅ | ✅ | ✅ | ✅ (API master) | ✅ |

---

## Roadmap Implementasi

Roadmap fase historis (`Fase 1–4` untuk AP, AR, GL Extended, Financial Reports, dan gap integrasi awal) telah **retired** karena seluruh modul inti tersebut beserta auto-posting jurnalnya telah selesai diimplementasikan.

Lihat roadmap kanonis terbaru dan prioritas pengembangan berikutnya di:
- **[v2.3-v3.0-roadmap.md](../roadmap/v2.3-v3.0-roadmap.md)** — Peta jalan strategis pasca-`v2.2.0`: **`v2.3.0` RELEASED (`2026-12-17`)**, **`v2.4.0` RELEASED (`2026-12-18`)**, dan **`v3.0.0` RELEASED (`2026-12-19`)** (Track 9A Multi-Book/PSAK 73/IC Elimination, 9B Finite CRP/MES/Co-By-Product/PLM-ECO, 9C Skala 50 Juta Baris/OpenTelemetry/ITGC); seluruh `G7–G12` tertutup penuh; memuat K1–K5, DAG 18 PR paralel 3 worker, 7 amandemen arsitektur mengikat `oracle`, dan Non-Goals.
- **[erp-competitive-analysis.md](../roadmap/erp-competitive-analysis.md)** — Analisis kompetitif edisi `v3.1.0` (`main @ a63328dfd`): metrik empiris, penutupan `G1–G6` serta `G7–G12`, matriks 12 domain vs 5 ERP pembanding (`[inferred]`), status faktual 8 dimensi (skor angka dihapus), kepatuhan 7 pilar regulasi Indonesia, status ekspor XML Coretax, serta bukti kesiapan produksi `v3.0.1`–`v3.1.0`.
- **[operations/on-premise-production-install.md](../operations/on-premise-production-install.md)** & **[operations/octane-ha-benchmark-2026-12-19.md](../operations/octane-ha-benchmark-2026-12-19.md)** — Instalasi produksi on-premise turnkey (Docker Compose, installer non-seed, drill backup/restore terenkripsi) dan laporan benchmark empiris 2-node Octane HA (`k6`).
- **[operations/scale-50m-architecture.md](../operations/scale-50m-architecture.md)** — Arsitektur skala 50 juta baris GL & mutasi stok: indeks covering, rollup multi-buku, cursor keyset 3-tuple, tuning MariaDB, dan `erp:scale-benchmark`.
- **[operations/opentelemetry-observability.md](../operations/opentelemetry-observability.md)** — Observability OpenTelemetry OTLP/HTTP JSON opsional: variabel `.env`, proteksi SSRF, redaksi, `/api/telemetry-status`, dan setup collector.
- **[module-priority-roadmap.md](../roadmap/module-priority-roadmap.md)** — Roadmap prioritas modul kompetitif (Phase 1–4: Track 1A Tax Split PPN/PPh, Track 1B O2C / `ProductPrice` V2 / `document_sequences`, Phase 2 Multi-Currency FX `H3-Wave2`, serta Phase 4 Manufacturing/MRP, Subscriptions `SubscriptionPlan` & `CustomerSubscription`, dan Multi-Company Consolidation) — seluruh Phase 1–4 (`92/92` PR) selesai pada `v1.8.0`.
- **[phase-1a-tax-coretax-blueprint.md](../roadmap/phase-1a-tax-coretax-blueprint.md)** — Blueprint teknis Track 1A untuk Tax Engine data-driven, dual-mode jurnal `v1.4.0`, Faktur Pajak/Bukti Potong, & ekspor Coretax DJP (`T1A-PR1`–`T1A-PR8`).
- **[phase-1b-o2c-pricing-blueprint.md](../roadmap/phase-1b-o2c-pricing-blueprint.md)** — Blueprint teknis Track 1B untuk O2C, Pricing (`ProductPrice` V2), dan `document_sequences` (`T1B-PR1`–`T1B-PR8`).
- **[phase-1-rollout-and-operations.md](../roadmap/phase-1-rollout-and-operations.md)** — Panduan rollout on-premise (`U4`), IT Ops & Laravel Octane (`U5`), Audit/Sign-off Pajak (`U6`), & tata kelola UU PDP/UU KUP.
- **[dokfin-capability-blueprint.md](../roadmap/dokfin-capability-blueprint.md)** — Blueprint & backlog PR atomik pascabiruprint `v1.9.0`–`v2.0.0` (Business Health Check, Payment Gateway, POS native, portal, HA/DR).
- **[high-availability-blueprint.md](../operations/high-availability-blueprint.md)**, **[disaster-recovery-runbook.md](../operations/disaster-recovery-runbook.md)**, **[iso-27001-control-mapping.md](../operations/iso-27001-control-mapping.md)** — Topologi HA multi-node, runbook DR teruji, dan pemetaan kontrol ISO/IEC 27001:2022 + retensi fiskal `10` tahun.
- **[erp-competitive-analysis.md](../roadmap/erp-competitive-analysis.md)** & **[platform-differentiation-strategy.md](../roadmap/platform-differentiation-strategy.md)** — Analisis kompetitif dan strategi diferensiasi Asisten AI, Mobile Barcode/Offline, & Hub Fase 4.

---

## Pending Decisions

| # | Decision | Context | Impact / Evidence | Status |
|---|----------|---------|-------------------|--------|
| 1 | `product_stocks.branch_id -> warehouse_id` | `14_inventory_design.md` Section 8 | `2026_05_24_000929_drop_product_stocks_table.php` men-drop `product_stocks`; `stock_movements` (`App\Models\StockMovement`) melacak `warehouse_id`, `balance_after`, `average_cost_after` pada 15 `movement_type` enum (`goods_receipt`, `supplier_return`, `transfer_out`, `transfer_in`, `adjustment_in`, `adjustment_out`, `production_consume`, `production_output`, `sales`, `sales_return`, `goods_receipt_reversal`, `supplier_return_reversal`, `adjustment_reversal`, `transfer_out_reversal`, `transfer_in_reversal`). | ✅ Resolved / Superseded |
| 2 | `journal_entry_id` pada GR, SR, Stock Adjustments & Stock Transfers | `13_purchasing_design.md` Section 6 & `14_inventory_design.md` Section 7 | Nullable FK `foreignId('journal_entry_id')->constrained('journal_entries')->nullOnDelete()` hadir di keempat tabel & model (`GoodsReceipt`, `SupplierReturn`, `StockAdjustment`, `StockTransfer` via `2026_05_23_131914`, `2026_02_27_050000`, `2026_11_23_110000`). | ✅ Resolved |
| 3 | AR/AP journal auto-posting | `15_accounts_payable_design.md`, `16_accounts_receivable_design.md`, `17_general_ledger_design.md` | `PostCustomerInvoiceJournalAction`, `PostArReceiptJournalAction`, `PostCreditNoteJournalAction`, `PostSupplierBillJournalAction`, `PostApPaymentJournalAction` (via `ResolveControlAccountAction`, `AccountMapping`; diuji di `ArJournalPostingTest` & `ApJournalPostingTest`). Memposting `line_total` (inklusif `tax_percent`) terhadap kontrol AR `11200` / AP `21100` untuk dokumen lama; pemisahan baris jurnal PPN/PPh (dual-mode) sudah tersedia via Phase 1 Track 1A ([module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) & [phase-1a-tax-coretax-blueprint.md](../roadmap/phase-1a-tax-coretax-blueprint.md)). | ✅ Resolved |
| 4 | ~~Products V1→V2 migration timing~~ | `archive/migration_plan_v1_to_v2.md` | Migrasi V2 core selesai; 5 tabel/model non-core yang semula stub kini `✅ Implemented` (Phase 1B/4A/4B). | ✅ Resolved |
| 5 | `document_sequences` table | `13_purchasing_design.md` | Diimplementasikan di Phase 1B (`DocumentSequence`, `2026_12_10_000010_create_document_sequences_table.php`; lihat [phase-1b-o2c-pricing-blueprint.md](../roadmap/phase-1b-o2c-pricing-blueprint.md)). | ✅ Resolved |

---

## Handoff Notes

> Section ini berisi context penting untuk agent atau developer yang melanjutkan pekerjaan.

### Arsitektur & Konvensi

- **Stack**: Laravel API + React Full SPA (BUKAN Inertia). Lihat `AGENTS.md`.
- **Auth**: Sanctum Bearer Token (stateless). Feature tests wajib `Sanctum::actingAs()`.
- **Pattern**: Controller tipis → Action classes → FilterService. Export pakai `columns()` pattern.
- **Skill docs**: `.claude/skills/` berisi template dan instruksi per tipe task.
- **Prompt docs**: `.claude/commands/` berisi workflow reusable (continue, checkpoint, create-feature, dll).

### Baseline Test

> Counts drift over time. Prefer live `./vendor/bin/sail test` and `docs/module-registry.md` for module-level inventory. Snapshot below is historical.

| Suite | Count (snapshot) | Command |
|-------|------------------|---------|
| Pest (all) | `1.300` berkas `*Test.php` (`1.308` berkas PHP di `tests/Feature` + `tests/Unit`; `+0` sejak `v3.9.4`; 2026-12-28; `10` shard) | `./vendor/bin/sail test` |
| Frontend unit | `37` berkas `*.test.mjs` (`+0` sejak `v3.9.4`; 2026-12-28; `361` test unik lulus di host) | `npm run test:frontend-unit` |
| Pest (products) | 54 | `./vendor/bin/sail test --group products` |
| E2E | `340` spec web aktif CI (`342` berkas `*.spec.ts` total; `164` direktori aktif dari `165`; `7` shard time-balanced) + `6` berkas spec di `tests/e2e-android/` (cakupan direktori CI otomatis via `.github/workflows/tests.yml` & `.github/ci/e2e-excluded.txt` dan seleksi `scripts/ci/e2e-select.sh`; lihat `docs/module-registry.md`) | `./vendor/bin/sail npm run test:e2e` |

### Completed Milestones

| Date | Milestone |
|------|-----------|
| 2026-12-28 | Patch release `v3.9.5` (issue [#2202](https://github.com/gmedia/erp/issues/2202)): snapshot stok tanpa `ROW_NUMBER()`, memo & push-down arus kas, tren bulanan tanpa join `accounts` dan inner agregat dibatasi COA (angka laporan identik byte-per-byte), harness `assistant:eval` memisahkan `security_violations` dari `refusal_accuracy` + `answer_excerpt` & fixture `pending_approvals` dan perluasan `RefusalDetector` (hanya harness eval; prompt chat & bundel UI tidak berubah, APK `29` tetap dipakai); `0` migrasi/izin/menu/endpoint baru; panduan upgrade [v3.9.4-to-v3.9.5](../upgrade/v3.9.4-to-v3.9.5.md) |
| 2026-12-28 | Patch release `v3.9.4` (issue [#2190](https://github.com/gmedia/erp/issues/2190)): UI mobile laporan keuangan/CRM inbox/MES/pagination/kendaraan/panduan diperbaiki, link panduan & anchor `#section` bekerja, data demo uang muka terisi dan kategori customer realistis, notifikasi persetujuan id/en, tombol Tanya AI di bantuan `?` dengan `page_context` dan prompt/harness Asisten yang diperbaiki, panel Metrik Sumber Daya admin Fase 1 (`GET /api/system-health/metrics`), `0` migrasi/izin/menu baru, APK `versionCode 29` (panduan upgrade [v3.9.3-to-v3.9.4](../upgrade/v3.9.3-to-v3.9.4.md)) |
| 2026-12-26 | Patch release `v3.9.1` (issue [#2128](https://github.com/gmedia/erp/issues/2128)): diagnostik pra-upgrade read-only, perbaikan prefill `LIKE` parsial dan penegakan `assistant_supports_tools`/`assistant_max_output_units`, fallback `locale: 'en'` panduan, `stop_grace_period` `130s` dan reaper `assistant:reap-stuck` terjadwal, `--with-assistant` pada `upgrade-onprem.sh`, indikator antrean/sisa token admin, pemilihan alat tanpa filler, dan kuota harian bawaan `500.000`; `1` migrasi aditif settings-only (`398` total), tanpa tabel/izin/menu baru (`306`/`640`/`208`), tanpa seeder wajib; `1.296` berkas Pest (`+3`); panduan upgrade [docs/upgrade/v3.9-to-v3.9.1.md](../upgrade/v3.9-to-v3.9.1.md); baseline empiris `main @ 31be5b23c`. |
| 2026-12-26 | Release cut `v3.9.0` (issue [#2111](https://github.com/gmedia/erp/issues/2111)): uang muka pelanggan (PSAK 115) dengan aplikasi valas ke pendapatan (ISAK 122 / PSAK 221), rumus sisa faktur bersama dengan `down_payment_applied`, perbaikan saldo `amount_received` dan aging AR as-of untuk giro mundur dan PPh berslip, tindak lanjut keamanan kata sandi/token/email persetujuan dan masker `pdf_signature_path`, hapus master terpakai `422`, serta isolasi unit test dan refresh shard; `6` migrasi aditif dari `v3.8.0` (`397` total), `306` tabel (`+2`), `640` izin (`+4`), `208` menu (`+1`), `1.293` berkas Pest (`+16`), `31` unit test frontend (`+1`); panduan upgrade [docs/upgrade/v3.8-to-v3.9.md](../upgrade/v3.8-to-v3.9.md); baseline empiris `main @ a8e9e65c4`. |
| 2026-12-24 | Release cut `v3.8.0` (issue [#2089](https://github.com/gmedia/erp/issues/2089)): login kata sandi memeriksa 2FA dan admin bisa mereset 2FA pengguna lain (izin baru `user.reset_two_factor`), kontak dan penanda tangan PDF per perusahaan dengan gambar tanda tangan di disk privat, lampiran jurnal dan faktur pelanggan, kata sandi saat ini wajib saat mengganti kata sandi, email notifikasi memakai SMTP dari Pengaturan, serta listener berjalan sekali per kejadian; `3` migrasi aditif dari `v3.7.1` (`391` total), `636` izin (`+1`), `1.277` berkas Pest (`+15`), `30` unit test frontend (`+3`); panduan upgrade [docs/upgrade/v3.7-to-v3.8.md](../upgrade/v3.7-to-v3.8.md); baseline empiris `main @ ac96102d7`. |
| 2026-12-24 | Patch release `v3.7.1` (issue [#2072](https://github.com/gmedia/erp/issues/2072)): paket izin bawaan pada `install-onprem.sh --init-reference`, pengirim contoh `no-reply@example.com` ditolak, `address` pelanggan wajib di API, kanal log `deprecations` untuk Octane, scheduler berhenti bersih, dan volume `app_logs`; tanpa migrasi (`388` tetap), `1.262` berkas Pest (`+2`); panduan upgrade [docs/upgrade/v3.7-to-v3.7.1.md](../upgrade/v3.7-to-v3.7.1.md); baseline empiris `main @ 8fc279223`. |
| 2026-12-24 | Release cut `v3.7.0` (issue [#2064](https://github.com/gmedia/erp/issues/2064)): paket izin siap pakai (enam bawaan), batas pemberian izin pada izin yang dimiliki pelaku, PDF berkop perusahaan untuk tujuh dokumen dan email untuk tiga dokumen, impor Excel/CSV pelanggan, produk, harga, dan bagan akun, pembalik jurnal manual, batas kredit di formulir pelanggan, serta perbaikan penagihan retur dan pembatalan faktur; `1` migrasi aditif dari `v3.6.0` (`388` total), `304` tabel (`+2`), `1.260` berkas Pest (`+12`), `27` unit test frontend (`+3`); panduan upgrade [docs/upgrade/v3.6-to-v3.7.md](../upgrade/v3.6-to-v3.7.md); baseline empiris `main @ 253aaa208`. |
| 2026-12-24 | Release cut `v3.6.0` (issue [#2038](https://github.com/gmedia/erp/issues/2038)): data dipisah per perusahaan dan cabang, enam ekspor XML Coretax mengikuti contoh resmi DJP (`6/6`; belum ada uji impor nyata ke portal Coretax), perbaikan PPN/piutang/nota kredit, instalasi baru siap pakai (`erp:bootstrap-company`, `13` cek Go-Live Readiness), penyusutan per perusahaan, tindak lanjut #1999–#2002, dan Paket 1A #2030–#2033; `14` migrasi aditif dari `v3.5.0` (`387` total), `1.248` berkas Pest (`+76`), `24` unit test frontend (`+4`), `336` spec E2E aktif (`+3`); panduan upgrade [docs/upgrade/v3.5-to-v3.6.md](../upgrade/v3.5-to-v3.6.md); baseline empiris `main @ 1f24512de`. |
| 2026-12-22 | Release cut `v3.5.0` (issue [#1904](https://github.com/gmedia/erp/issues/1904)): zero-migration minor — patch keamanan `plist` `5.0.1` (`GHSA-rwwr-mcmf-whxp`) dan `league/commonmark` `2.11.1` (`GHSA-3jp3-hwvj-8g9p`), tool Asisten AI read-only `MonthEndCloseReadinessTool` + 2 prompt ringkasan eksekutif EN/ID, validasi klien pra-unggah berkas & header CSV migrasi data, perbaikan audit visual 4-mode (`bpa-rules`, `emeterai`, `system-health`, `Switch`/`RadioGroup`, stepper mobile `data-migration`), E2E `stock-movement` deterministik, penyelarasan Prettier, percepatan Pest, aturan `tmpfs` worker sewaan non-demo, right-sizing shard CI `10` Pest + `7` E2E; tanpa migrasi baru dari `v3.4.0` (`373` total), `1.172` berkas Pest (`+1`), `20` unit test frontend (`+1`), `74` berkas layanan & `26` tool Asisten AI; panduan upgrade [docs/upgrade/v3.4-to-v3.5.md](../upgrade/v3.4-to-v3.5.md); baseline empiris `main @ 16a91f793`. |
| 2026-12-21 | Release cut `v3.4.0` (issue [#1870](https://github.com/gmedia/erp/issues/1870)): ops completeness, phpseclib patch, container hygiene & CI speedup — patch keamanan `phpseclib/phpseclib` `4.0.5` (`5` advisory termasuk HIGH `GHSA-r4vx-8c4x-f5m8`), webhook kegagalan backup terjadwal `system_health.backup.failed` + verifikasi HMAC PHP, root `.dockerignore` + layer `http/Dockerfile` lebih ramping + penghapusan label `maintainer` bermerek, pembersihan drift Prettier, dan percepatan CI/test (skip rebuild base image, mapping affected-tests, `RefreshDatabaseSeededOnce`, refresh shard Pest/E2E, `Run Duster` ter-scope); tanpa migrasi baru dari `v3.3.0` (`373` total), `1.171` berkas Pest (`+0`), `19` unit test frontend; panduan upgrade [docs/upgrade/v3.3-to-v3.4.md](../upgrade/v3.3-to-v3.4.md); baseline empiris `main @ ee9426635`. |
| 2026-12-21 | Release cut `v3.3.0` (issue [#1844](https://github.com/gmedia/erp/issues/1844)): Faster Cutover & Unattended Ops — paket ZIP templat cutover + API referensi cabang/gudang, switch baris ilustrasi + panel Referensi Cabang & Gudang, webhook peringatan HTTPS eksternal `SYSTEM_HEALTH_ALERT_WEBHOOK_*`, dan peringatan split-brain upgrade dengan `APP_IMAGE` aktual; tanpa migrasi baru dari `v3.2.1`/`v3.2.0` (`373` total), `+2` endpoint di `routes/api/data-migration.php` (tetap `160` berkas route), `1.171` berkas Pest (`+3`), `19` unit test frontend; panduan upgrade [docs/upgrade/v3.2-to-v3.3.md](../upgrade/v3.2-to-v3.3.md); baseline empiris `main @ 75189b162`. |
| 2026-12-21 | Patch rilis `v3.2.1` (issue [#1834](https://github.com/gmedia/erp/issues/1834)): hardening rehearsal pilot End-to-End (`system-health:run`, `SPLIT-BRAIN WARNING`, `CREATE`/`DROP` `--help`, `proxy_hide_header X-Content-Type-Options;`, dokumentasi HTTPS `11/12` & `HTTPS_PORT`), installer `--init-reference` tanpa `CoaSeeder`, hapus `41510 Sales Discounts` duplikat preset `trading`, bump `setup-php`/Composer `5`/npm `19`; tanpa migrasi baru dari `v3.2.0`/`v3.1.1`/`v3.1.0` (`373` total), `1.168` berkas Pest, `19` unit test frontend; baseline empiris `main @ 14255762f`. |
| 2026-12-20 | Rilis `v3.2.0` (issue [#1825](https://github.com/gmedia/erp/issues/1825)): Release cut Pilot Go-Live Kit — CLI `erp:bootstrap-company` (preset COA industri `general`/`trading`/`services`/`manufacturing`, jurnal pembukaan nol, idempoten, aturan pajak per perusahaan, sinkronisasi izin penuh), script upgrade rolling & rollback `scripts/ops/upgrade-onprem.sh` (backup-first, 2× `nginx -s reload`, tanpa `optimize:clear`, `erp:doctor --strict`, `APP_IMAGE` atomik) + runbook [on-premise-upgrade-rollback.md](../operations/on-premise-upgrade-rollback.md), ekspor templat cutover CSV/XLSX (`GET /api/data-migration/templates/{sourceSystem}/{entityType}`), perbaikan race `offline_namespace_missing`, pemolesan bahasa Indonesia Go-Live Readiness, urutan MES deterministik, checklist [pilot-go-live-checklist.md](../operations/pilot-go-live-checklist.md), hardening Nightly E2E; tanpa migrasi baru dari `v3.1.1`/`v3.1.0` (`373` total), `+1` endpoint di `routes/api/data-migration.php` (tetap `160` berkas route), `1.168` berkas Pest (`+3`), `19` unit test frontend (`+1`); panduan upgrade [docs/upgrade/v3.1-to-v3.2.md](../upgrade/v3.1-to-v3.2.md); baseline empiris `main @ 8bf8d8fc1`. |
| 2026-12-19 | Rilis `v3.1.1` (issue [#1807](https://github.com/gmedia/erp/issues/1807)): patch performa & hardening produksi — optimasi bootstrap `/api/me` (`<= 5` query hangat, cache bersama Valkey, mode slim `X-Include-Translations: 0`, `ETag`/`304` terjemahan content-hashed aman HA), cache i18n klien, lokalisasi Go-Live Readiness `id`/`en`, hardening instalasi on-premise greenfield (`mariadb-client`, `--env-file`, prioritas `AWS_PRIVATE_BUCKET`, bootstrap kesiapan hari pertama; `erp:doctor --strict` `12/12` OK), presisi attestation CI, dan benchmark Octane HA `v3.1.1` (`/api/me` slim `742.699 B -> 75.006 B`, soak p95 `379,34 -> 276,44 ms`, p99 `819,21 -> 459,91 ms`); tanpa migrasi baru dari `v3.1.0` (`373` total), `1.165` berkas Pest (`+1`), `18` unit test frontend (`+1`); baseline empiris `main @ ea01ea15e`. |
| 2026-12-19 | Rilis `v3.1.0` (issue [#1793](https://github.com/gmedia/erp/issues/1793)): Release cut Enterprise On-Premise Production Readiness & CI/Docs Quick Wins — stack produksi Docker Compose turnkey, `erp:doctor`, Go-Live Readiness Checklist, validasi XSD Coretax `v2026.1` (backend + UI), External API v1 Integrator Pack, suite `k6` + benchmark 2-node Octane HA, workflow CI DR mingguan (run `50484085022` SUCCESS), `npm audit` `0 vulnerabilities`; tanpa migrasi baru dari `v3.0.1` (`373` total; `+1` aditif dari `v3.0.0`), `1.164` berkas Pest; panduan upgrade [docs/upgrade/v3.0-to-v3.1.md](../upgrade/v3.0-to-v3.1.md); baseline empiris `main @ a63328dfd`. |
| 2026-12-19 | Patch rilis `v3.0.1` (issue [#1763](https://github.com/gmedia/erp/issues/1763)): hardening keamanan & integritas `23/23` temuan audit `v2.2.0..v3.0.0` ([laporan audit](../audit/v2.3-v3.0-security-review-2026-12-19.md)), remediasi audit visual 4-mode `21` route `v2.3.0–v3.0.0`, CI/Octane HA; `1` migrasi aditif (`373` total), `1.158` berkas Pest; tanpa route/model/menu/izin/panduan baru; baseline empiris `main @ a957fcc36`. |
| 2026-12-19 | Rilis `v3.0.0` (issue [#1733](https://github.com/gmedia/erp/issues/1733)): Track 9A Enterprise Group Accounting (Parallel Multi-Book, IC Unrealized Inventory Elimination, PSAK 73 Leases, Multi-Book Bridge), Track 9B Advanced Shop-Floor & Process Manufacturing (Finite CRP, Co/By-Product Joint Cost, PLM/ECO, Tablet MES 1-tap), Track 9C Skala 50 Juta Baris GL, OpenTelemetry OTLP & Paket Audit ITGC Big-4; `15` migrasi aditif (`372` total, `302` tabel aktif), akun COA `12500`/`12510`/`22500`, `6` menu & `32` izin baru (`207`/`635`), `6` panduan baru (`97`), `333` spec E2E aktif; panduan upgrade [docs/upgrade/v2.4-to-v3.0.md](../upgrade/v2.4-to-v3.0.md); baseline empiris `main @ f8c730e5b`. |
| 2026-12-18 | Rilis `v2.4.0` (issue [#1666](https://github.com/gmedia/erp/issues/1666)): Track 8A On-Premise AI OCR, 3-Way Match & Proactive Financial Anomaly Guard (`G11`) dan Track 8B Visual BPA Rules, Scheduled Pivot BI & Custom Fields v2 (`G10`); `7` migrasi aditif (`357` total, `288` tabel aktif), `2` menu & `13` izin baru (`201`/`603`), `2` panduan baru (`91`), `326` spec E2E aktif; panduan upgrade [docs/upgrade/v2.3-to-v2.4.md](../upgrade/v2.3-to-v2.4.md); baseline empiris `main @ fd92e64a`. |
| 2026-12-17 | Rilis `v2.3.0` (issue [#1625](https://github.com/gmedia/erp/issues/1625)): Track 7A Guided Cutover & Opening Balance Migration Engine (`G8`), Track 7B-1 Kontrabon & 3-Stage Giro Mundur (`G9` Wave 1), Track 7B-2 SNAP BI Banking/Peruri e-Meterai/Marketplace ATP Buffer (`G9` Wave 2), Track 7C Offline RF WMS PWA & Scoped Integration Platform (`G12` Wave 1); `16` migrasi aditif (`350` total, `280` tabel aktif), akun COA `39900`/`11150`/`21170`, `6` menu & `19` izin baru (`199`/`590`), `5` panduan baru (`89`), `321` spec E2E aktif; panduan upgrade [docs/upgrade/v2.2-to-v2.3.md](../upgrade/v2.2-to-v2.3.md); baseline empiris `main @ 7e62bbc3`. |
| 2026-12-17 | Rilis `v2.2.0` (issue [#1575](https://github.com/gmedia/erp/issues/1575)): pemolesan UX/design system (IBM Plex Sans/Mono, shadcn date picker, menu Rekrutmen bertingkat, redesain CRM/Finance/Vehicle Loans/Tax Reconciliation, audit visual `18/18` desktop+mobile light/dark), resiliensi `429`, demo seeder realistis pasca-`v1.8.0`, CI Pest `12`/E2E `10` shard time-balanced (`#1551`, `#1552`, `#1572`, `#1573`), GitHub Actions Node 24 (`#1561`), Dependabot/audit CI (`#1498`, `#1556`, `#1560`), bundel Composer/Actions/npm (`#1499`, `#1505`, `#1567`), Larastan 3.16 (`#1537`), patch Symfony (`#1531`) & Guzzle 7.19.1 (`#1562`); panduan upgrade [docs/upgrade/v2.1.1-to-v2.2.md](../upgrade/v2.1.1-to-v2.2.md); tanpa migrasi baru. |
| 2026-12-15 | Rilis patch `v2.1.1` (issue [#1495](https://github.com/gmedia/erp/issues/1495)): remediasi audit Track 6C ([#1485](https://github.com/gmedia/erp/issues/1485), [laporan audit](../audit/track-6c-security-review-2026-12-15.md)) — hardening omnichannel ([#1494](https://github.com/gmedia/erp/pull/1494)/[#1489](https://github.com/gmedia/erp/issues/1489)), Field Sales/Marketplace ([#1492](https://github.com/gmedia/erp/pull/1492)/[#1490](https://github.com/gmedia/erp/issues/1490)), upgrade dependensi ([#1493](https://github.com/gmedia/erp/pull/1493)/[#1491](https://github.com/gmedia/erp/issues/1491)), CI Pest `12`/E2E `10` shard ([#1486](https://github.com/gmedia/erp/pull/1486)/[#1484](https://github.com/gmedia/erp/issues/1484)), auto-load route API ([#1487](https://github.com/gmedia/erp/pull/1487)/[#1483](https://github.com/gmedia/erp/issues/1483)); panduan upgrade [docs/upgrade/v2.1.0-to-v2.1.1.md](../upgrade/v2.1.0-to-v2.1.1.md); tanpa migrasi baru. |
| 2026-12-15 | Rilis `v2.1.0` (issue [#1480](https://github.com/gmedia/erp/issues/1480)): Track `6C` CRM Omnichannel (`T6C-CRM-PR1..4`), Field Sales GPS (`T6C-FS-PR1..4`), dan Marketplace (`T6C-MKT-PR1..4`) selesai (12 PR: #1464, #1465, #1466, #1468, #1467, #1469, #1473, #1475, #1472, #1474, #1478, #1479); panduan upgrade [docs/upgrade/v2.0-to-v2.1.md](../upgrade/v2.0-to-v2.1.md); baseline empiris `main @ 2280350e`. CI Pest `10` shard / E2E `8` shard (#1477) dan pembaruan docs/agent rules (#1444, #1446–#1449, #1451, #1470). |
| 2026-12-14 | Rilis interim `v1.10.0` (`CHANGELOG.md` `[1.10.0]`, panduan `docs/upgrade/v1.9-to-v1.10.md`, issue [#1412](https://github.com/gmedia/erp/issues/1412)): Track 6D HRM `8/8` PR ter-merge (#1399–#1411), `5C-2` `PR3` (#1410), keamanan biometrik #1406, penyegaran dokumen #1409, gerbang CI cepat #1425 + audit #1429. iOS `5C-2` ditunda (keputusan pemilik `2026-12-14`). Track 6A masih berjalan dan masuk `v2.0.0`. |
| 2026-12-14 | Dokumen rilis `v2.0.0` (`CHANGELOG.md` `[2.0.0]`, panduan `docs/upgrade/v1.10-to-v2.0.md`, issue [#1438](https://github.com/gmedia/erp/issues/1438)): Track 6A `PR1–PR9` ter-merge (#1424, #1427, #1430, #1434, #1433, #1436, #1437, #1426, #1431); `PR10` (#1422) in flight dan belum di-merge. |
| 2026-12-14 | Finalisasi `v2.0.0` (issue [#1441](https://github.com/gmedia/erp/issues/1441)): Track 6A `PR1–PR10` ter-merge; `PR10` = [#1440](https://github.com/gmedia/erp/pull/1440) (suite keamanan lintas-tenant, demo seeder idempoten, panduan [user-guide-custom-fields-pivot.md](../user-guide-custom-fields-pivot.md), E2E). Track 6A selesai dan dirilis di `v2.0.0`. |
| 2026-12-13 | Rilis `v1.9.0` dipotong (`CHANGELOG.md` `[1.9.0]`, panduan `docs/upgrade/v1.8-to-v1.9.md`); baseline di header diperbarui ke `main @ 71324628`. Keputusan pemilik: iOS Track `5C-2` ditunda, `5C-2` Android-first (`T5C2-PR4..6` ke backlog pasca-`v1.9.0`) |
| 2026-12-11 | Reconcile `IMPLEMENTATION_STATUS.md` ke snapshot pascabiruprint `main @ b7dedd6e` (`119` route API, `167` menu, `77` panduan, `204` model top-level, `273` migrasi, `80` seeder top-level, `218` tabel aktif [`201 + 17`], `138` model ULID); tambah modul Business Health Check, Payment Gateway opsional, Portal Identity, Bank H2H AP Disbursement, Native POS, serta track 5A/5D — #1330 |
| 2026-12-08 | Reconcile `IMPLEMENTATION_STATUS.md` ke baseline `v1.8.0` (113 route files, 158 menu entries, 74 user guides, 187 models, 241 migrations, 67 seeders); 5 stub V2 + `Company` → `✅ Implemented`; tambah modul Phase 1–4 (Tax/CoreTax, Sales O2C, Multi-Currency FX, Treasury, Advanced WMS, HRM/Payroll/ESS, CRM, Subscriptions, Manufacturing/MRP, Projects/PSA, Multi-Entity Consolidation, Webhooks & API Keys) — #1156 |
| 2026-12-05 | Reconcile `IMPLEMENTATION_STATUS.md` dengan baseline `HEAD a57cc6bc` (74 API route files, 107 menu entries, 62 user guides, 109 top-level models, 157 migrations); tambah Asisten AI F0+F1, Inter-Branch Clearing (`1999-IBC`), IDR-Only Currency Policy, Chunked Uploads, Capacitor Mobile Multi-Company Build; audit jujur 5 model stub V2 + `Company` stub; rekonsiliasi Pending Decisions #1–#3 & retire legacy `Fase 1–4` ke `docs/roadmap/module-priority-roadmap.md` |
| 2026-11-28 | Status modul baru: vehicle-loans, system-health, security-logs, audit-logs, notifications, device-tokens, user-guide, social-login, backup |
| 2026-08-05 | Budget variance report E2E on PR #75 (`tests/e2e/budget-variance-report/`) |
| 2026-08-05 | Budget design + status: E2E suite on PR #72 (`tests/e2e/budgets/`) |
| 2026-08-04 | Docs cleanup: budget design truth, status table +19–23, Sonar progress frozen |
| 2026-06-25 | Sonar batch E regression closed; gate OK, coverage 95.5% |
| 2026-06-22 | Budget Management module implemented (Pest; E2E later on PR #72) |
| 2026-05-15 | Financial Reports module complete (PR #13) |
| 2026-05-13 | General Ledger Extended module complete (PR #12) |
| 2026-05-11 | Accounts Receivable module complete (PR #11) |
| 2026-05-10 | Accounts Payable module complete (PR #10) |
| 2026-05-02 | Products V1→V2 migration complete (Fase 1-8) |
| 2026-05-01 | Style deduplication refactor complete |
| 2026-04-30 | Style consistency polish complete (Tahap 0-6) |
| 2026-04-13 | Sonar refactor: 0% duplication, 89.3% coverage |

### Cara Melanjutkan

1. Baca issue yang diklaim di https://github.com/gmedia/erp/issues (`gh issue view N --comments`, marker `<!-- checkpoint -->`; fallback: `gh api repos/gmedia/erp/issues/N/comments --jq '.[] | .body'`) untuk status handoff aktif. `task.md` deprecated.
2. Jalankan `/continue-progress` (`.claude/commands/continue-progress.md`) untuk workflow standar.
3. Pilih task dari [module-priority-roadmap.md](../roadmap/module-priority-roadmap.md) berdasarkan prioritas bisnis.
4. Gunakan skill yang sesuai dari `.claude/skills/`.
5. Setelah selesai, update dokumen ini dan tulis checkpoint ke issue tersebut (`/checkpoint-progress`).
