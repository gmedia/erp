# Mobile E2E (Android emulator)

Dokumen ini mencatat prasyarat dan langkah instalasi untuk smoke test dan E2E Android (Capacitor). Issue: #547.

## Identitas aplikasi

- `applicationId` / namespace: `com.example.erp` (sumber: `android/app/build.gradle`).
- `capacitor.config.ts` membaca `CAPACITOR_APP_ID`, default `com.example.erp`.
- Job `mobile_emulator` di `.github/workflows/tests.yml` memakai env `ANDROID_APP_ID: com.example.erp` di level job. Ubah nilai itu bila `applicationId` berubah.

## Prasyarat mesin

| Komponen | Versi | Lokasi |
|----------|-------|--------|
| JDK | 21 (Temurin) | `<path-jdk-21>` |
| Android cmdline-tools | 11076708 | `~/Android/Sdk/cmdline-tools/latest` |
| platform-tools, emulator | terbaru dari sdkmanager | `~/Android/Sdk` |
| Platform | `platforms;android-34` | `~/Android/Sdk/platforms` |
| System image | `system-images;android-34;google_apis;x86_64` | `~/Android/Sdk/system-images` |
| Build tools | `build-tools;34.0.0` | `~/Android/Sdk/build-tools` |
| AVD | `erp_api34` (pixel_5) | `~/.android/avd` |
| Node.js | 22 (minimal 20) | `~/opt/node22` (dipakai `scripts/e2e-android.sh` bila ada) |
| Library X11 + PulseAudio | paket Debian (`libx11-6`, `libx11-xcb1`, `libpulse0`, …) | direktori user, mis. `~/opt/x11-libs` |

KVM wajib: `/dev/kvm` harus bisa diakses user yang menjalankan emulator (grup `kvm` atau ACL). Tanpa itu emulator x86_64 menolak boot dengan pesan "requires hardware acceleration". Cek cepat: `test -r /dev/kvm && test -w /dev/kvm && echo OK`. `emulator -accel-check` harus melaporkan akselerasi KVM, bukan `LINE_NOT_FOUND`.

Status verifikasi (per mesin, dicatat agar tidak diulang):

Mesin pengembangan (desktop, X11 tersedia):
- JDK 21 Temurin terpasang di `<path-jdk-21>` (`java -version` OK).
- cmdline-tools, platform-tools, emulator, `platforms;android-34`, `system-images;android-34;google_apis;x86_64`, `build-tools;34.0.0`, dan AVD `erp_api34` sudah ada di `~/Android/Sdk`.
- Akses `/dev/kvm` sudah tersedia untuk user agent (verifikasi: `test -r /dev/kvm && test -w /dev/kvm`).
- `bash scripts/e2e-android.sh` lulus di mesin ini: 2 passed (login + Departments), sekitar 140 dtk total dengan build, cap sync, gradle, boot emulator, dan install APK.

Server shared 4 vCPU/8 GB dengan KVM, headless tanpa X11 (verifikasi 2026-11-28):
- Prasyarat dipasang tanpa sudo sesuai langkah di bawah: JDK 21 Temurin di `~/opt`, cmdline-tools `latest` di `~/Android/Sdk`, paket `platform-tools`, `emulator`, `platforms;android-34`, `system-images;android-34;google_apis;x86_64`, `build-tools;34.0.0`, dan AVD `erp_api34` (pixel_5).
- `compileSdk`/`targetSdk` proyek = 36 (`android/variables.gradle`), jadi `platforms;android-36` dan `build-tools;35.0.0` ikut dibutuhkan; AGP mengunduhnya otomatis selama lisensi sudah diterima.
- Host tanpa Node global: Node 22 dipasang di `~/opt/node22` (dipakai `scripts/e2e-android.sh` lewat `NODE22_HOME`).
- Host tanpa X11: binary `emulator` tetap butuh `libX11.so.6`, `libX11-xcb.so.1`, dan `libpulse.so.0` walau dijalankan dengan `-no-window`. Tanpa itu muncul `libX11.so.6: cannot open shared object file` atau segfault. Dipasang tanpa sudo (`apt-get download` + `dpkg-deb -x` ke `~/opt/x11-libs`), lalu `LD_LIBRARY_PATH` diarahkan ke `~/opt/x11-libs/usr/lib/x86_64-linux-gnu`.
- Grup `kvm` baru aktif setelah login ulang, jadi perintah emulator dijalankan lewat `sg kvm -c '...'`. `sg`/`newgrp` membuang `LD_LIBRARY_PATH` dari lingkungan induk, sehingga variabel itu harus di-export di dalam perintah atau script yang dijalankan `sg`. `emulator -accel-check` melaporkan `KVM (version 12) is installed and usable`.
- `bash scripts/e2e-android.sh` lulus: 2 passed (login + Departments) dalam 348 dtk, termasuk build mobile, cap sync, gradle, boot emulator, install APK, dan kedua spec.
- Verifikasi ulang (2026-11-28, mesin yang sama, setelan default script): `sg kvm -c '...'` lulus lagi — 2 passed dalam 2,3 menit, total 5,7 menit termasuk build, cap sync, gradle, boot emulator, dan install APK. Jadi kegagalan di butir berikut bersifat intermiten, bukan selalu terjadi.
- Setelan emulator default script (`-memory 2048 -cores 2`) tidak stabil di mesin shared ini: 2 dari 3 putaran gagal dengan `Target page, context or browser has been closed` (WebView tertutup saat spec mengisi form). Selisih kode aplikasi mobile antar putaran hanya satu `className`, jadi penyebabnya batas sumber daya, bukan regresi fitur.
- Setelan stabil di mesin shared: boot emulator manual dengan `-memory 3072 -cores 4`, lalu jalankan spec dengan `E2E_ANDROID_SKIP_EMULATOR=1 bash scripts/e2e-android.sh` (script memakai emulator yang sudah berjalan). Hasil: 2 passed dalam 1,3 menit.

## Langkah instalasi (sekali per mesin)

1. Node.js 22 (bila host belum punya Node >= 20; dipakai `scripts/e2e-android.sh`):
   ```bash
   curl -sSL -o node22.tar.xz https://nodejs.org/dist/v22.14.0/node-v22.14.0-linux-x64.tar.xz
   tar xJf node22.tar.xz && mv node-v22.14.0-linux-x64 ~/opt/node22
   ```
2. JDK 21: unduh tarball Temurin 21 (linux x64) dari Adoptium, ekstrak ke `~/opt`. Tanpa sudo.
3. Android cmdline-tools: unduh zip `commandlinetools-linux-*_latest.zip` dari dl.google.com, ekstrak ke `~/Android/Sdk/cmdline-tools/latest` (isi zip ada di subfolder `cmdline-tools/`, rename menjadi `latest`).
   Bila `unzip` tidak ada di host: `python3 -c "import zipfile; zipfile.ZipFile('cmdline-tools.zip').extractall('.')"`.
4. Env:
   ```bash
   export JAVA_HOME="<path-jdk-21>"
   export ANDROID_HOME=~/Android/Sdk
   export ANDROID_SDK_ROOT=$ANDROID_HOME
   export PATH="$JAVA_HOME/bin:$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$ANDROID_HOME/emulator:$PATH"
   ```
5. Lisensi dan paket:
   ```bash
   yes | sdkmanager --licenses
   sdkmanager "platform-tools" "emulator" "platforms;android-34" "platforms;android-36" \
     "system-images;android-34;google_apis;x86_64" "build-tools;34.0.0" "build-tools;35.0.0"
   ```
6. AVD headless:
   ```bash
   echo no | avdmanager create avd -n erp_api34 \
     -k "system-images;android-34;google_apis;x86_64" -d pixel_5 --force
   ```
7. Host headless tanpa X11 (mis. server): pasang library runtime emulator ke direktori user, tanpa sudo.
   ```bash
   mkdir -p ~/opt/x11-libs && cd /tmp
   apt-get download libx11-6 libx11-xcb1 libpulse0 libxcb1 libxau6 libxdmcp6 libbsd0 libmd0 \
     libxext6 libxi6 libxkbfile1 libdrm2 libpciaccess0 libnss3 libnspr4 libsndfile1 libasyncns0
   for f in *.deb; do dpkg-deb -x "$f" ~/opt/x11-libs; done
   export LD_LIBRARY_PATH="$HOME/opt/x11-libs/usr/lib/x86_64-linux-gnu:$HOME/opt/x11-libs/usr/lib/x86_64-linux-gnu/pulseaudio"
   ```
   Cek: `ldd $ANDROID_HOME/emulator/emulator | grep "not found"` harus kosong.
8. Boot test (matikan dengan `adb emu kill` setelah selesai). Bila grup `kvm` baru ditambahkan ke user,
   bungkus perintah dengan `sg kvm -c '...'` dan export env di dalam script yang dipanggil:
   ```bash
   emulator -avd erp_api34 -no-window -gpu swiftshader_indirect -no-audio \
     -no-boot-anim -no-snapshot -memory 2048 -cores 2 &
   adb wait-for-device
   adb shell getprop sys.boot_completed
   ```

Laravel wajib siap sebelum `scripts/e2e-android.sh`: Sail jalan, `migrate:fresh --seed` sudah dijalankan, dan
`public/build/manifest.json` ada (`npm run build`) — tanpa manifest, halaman 500 "Vite manifest not found" di WebView.

Batas sumber daya mesin pengembangan: 4 CPU, sekitar 8 GB RAM. Hentikan Vite dev dan proses berat lain sebelum emulator jalan.
Di mesin shared dengan 4 vCPU/8 GB, setelan default script (`-memory 2048 -cores 2`) sering membuat WebView tertutup di tengah
spec (`Target page, context or browser has been closed`). Bila itu terjadi, boot emulator manual dengan `-memory 3072 -cores 4`
lalu jalankan spec memakai `E2E_ANDROID_SKIP_EMULATOR=1` (lihat "Status verifikasi").

## Workflow CI `e2e-android`

- File: `.github/workflows/e2e-android.yml` (terpisah dari `tests.yml`, tidak masuk job `ci`, tidak memblokir merge). Issue: #550.
- Pemicu: PR yang menyentuh path mobile, jadwal harian, dan `workflow_dispatch`.
  Daftar `paths` di `on.pull_request` (semua harus ada di repo):
  - Build & platform: `android/**`, `capacitor.config.ts`, `vite.mobile.config.ts`, `playwright.android.config.ts`, `scripts/build-company-mobile.sh`
  - Test & skrip: `tests/e2e-android/**`, `scripts/e2e-android.sh`, `scripts/ci/e2e-android-ci.sh`
  - Fitur mobile di aplikasi: `resources/js/lib/axios.ts`, `resources/js/hooks/useMobileUpdateCheck.ts`, `resources/js/components/mobile-app/**`, `resources/js/pages/mobile-app/**`
  - Backend pendukung: `routes/api/mobile-app.php`, `app/**/MobileApp*/**` (endpoint `/api/mobile-app/latest`)
  - Workflow itu sendiri: `.github/workflows/e2e-android.yml`
  - `package.json` sengaja **tidak** dipakai sebagai pemicu karena terlalu sering berubah; perubahan dependensi `@capacitor/*` baru ikut teruji pada jadwal harian atau `workflow_dispatch`. Catatan ini bagian dari keputusan issue #635.
- Alur: aktifkan KVM via udev, Sail + `migrate:fresh --seed`, lalu `android-emulator-runner` (API 34, `-no-window`) yang memanggil `scripts/e2e-android.sh` dengan `E2E_ANDROID_SKIP_EMULATOR=1`. Backend untuk emulator = `http://10.0.2.2:82`.
- Emulator CI memakai `-memory 3072` (bukan 2048): pada 2048 WebView kadang ditutup tepat saat
  spec mulai sehingga muncul `Target page, context or browser has been closed` tanpa crash/ANR
  di logcat. `playwright.android.config.ts` juga memberi `retries: 1` hanya saat `CI` aktif
  untuk menyerap flake sumber daya itu; lokal tetap 0.
- Artefak saat gagal: laporan Playwright (`e2e/test-results-android`), logcat, screenshot, dan log Laravel.
- `E2E_ANDROID_SKIP_EMULATOR=1` memakai emulator yang sudah berjalan (tidak boot dan tidak dimatikan oleh script). Default lokal tidak berubah.

## Spec E2E fitur mobile (#636)

`tests/e2e-android/android-mobile-features.spec.ts` menguji fitur mobile baru di WebView emulator:

- **Pengingat pembaruan** — rilis uji dibuat lewat API admin `/api/mobile-app-releases`
  (APK uji = zip kosong 22 byte ber-magic `PK`). Tanpa rilis aktif tidak ada banner; rilis opsional
  memunculkan banner "Versi baru … tersedia" yang bisa ditutup; `min_supported_version_code` lebih
  tinggi memunculkan dialog "Pembaruan wajib" tanpa tombol tutup.
- **Halaman `/mobile-app`** — versi, ukuran, SHA-256, dan tombol Unduh tampil; kartu QR
  (`hidden md:block`) tidak tampil pada lebar ponsel.
- Rilis uji dinonaktifkan di `afterAll` (endpoint rilis tidak punya operasi hapus).

Variabel yang dipakai spec dan di-set oleh `scripts/e2e-android.sh`:

| Variabel | Arti |
|----------|------|
| `VITE_APP_VERSION_CODE` | Kode versi build mobile. Default = timestamp build (`date +%s`) agar rilis uji selalu bisa lebih baru tanpa bentrok unique index `version_code`. |
| `E2E_ANDROID_APP_VERSION_CODE` | Nilai yang sama, dibaca spec untuk menyusun rilis uji. |
| `E2E_ANDROID_API_URL` | `http://127.0.0.1:<APP_PORT>` untuk memanggil API admin dari proses Playwright (WebView sendiri memakai `10.0.2.2`). |
| `E2E_ANDROID_SHOT_DIR` | Folder bukti screenshot (default `e2e/test-results-android/shots`). |

Script juga menyalakan `settings put global hide_error_dialogs 1`. Di emulator shared yang lambat,
dialog sistem "… isn't responding" mencuri fokus dari aplikasi sehingga WebView berhenti melukis dan
`adb exec-out screencap` menampilkan frame basi. Screenshot diambil setelah `networkidle`, dua
`requestAnimationFrame`, dan jeda 1,5 dtk karena emulator sering melukis satu frame di belakang DOM.
Argumen tambahan diteruskan ke Playwright, mis. `bash scripts/e2e-android.sh --last-failed`.

## Batasan

- Dialog native Android (izin, share sheet) tidak teruji oleh Playwright WebView.
- Emulator membutuhkan KVM. Tanpa KVM, tidak ada E2E Android lokal.
- Job `mobile_emulator` di CI hanya berjalan lewat `workflow_dispatch` dan `continue-on-error`.
