# Catatan Audit Dependensi (Composer & npm)

Catatan baseline audit dependensi per 2027-01-02 (`main @ cf38fab0f`, `v3.10.2`; patch npm aman 2027-01-02 pada issue #2349). Dokumen ini mencatat advisory yang tersisa, alasan penerimaan, dan cara verifikasi tanpa menekan advisory keamanan nyata.

## Composer

- `composer audit --locked` (langkah CI `Dependency audit`) melaporkan 1 advisory sebelum patch: `spomky-labs/cbor-php` `3.5.0`, severity medium, `PKSA-mrw2-86qh-r9n4` / `GHSA-g5f9-xc77-6mhq` - `decode()` pada map bersarang melalui key dapat menghabiskan CPU/memori. Rentang terdampak `>=3.4.2,<3.4.5|>=3.5.0,<3.5.2`.
- Perbaikan patch `3.5.2` tersedia dan kompatibel dengan batasan `web-auth/webauthn-lib` (`^3.4`). Lock di-update `3.5.0 -> 3.5.2` tanpa perubahan kode aplikasi; `composer audit --locked` sekarang `0` advisory (`No security vulnerability advisories found.`).
- `composer audit` tanpa `--locked` memeriksa `vendor/` yang terpasang. Setelah lock berubah, jalankan `composer install` (atau pakai `--locked` seperti CI) agar vendor tidak tertinggal di versi lama.

## npm

- Baseline sebelum patch aman (2027-01-02, `main @ cf38fab0f`): `npm audit` penuh melaporkan 12 temuan (4 high, 7 moderate, 1 low). `npm audit --omit=dev` melaporkan 6 temuan (4 moderate, 2 low, 0 high) lewat dependency produksi `@capacitor/cli@8.7.2` (`tar`, `glob`, `minimatch`, `rimraf`, `@isaacs/nonrecursive-glob-match`), semua `fixAvailable: true`; `npm audit --omit=dev --audit-level=high` exit `0`.
- Patch aman yang diterapkan (tanpa `--force`, tanpa major upgrade, tanpa menyentuh `@capacitor/assets`/`@capacitor/cli`):
  - `minimatch` `11.0.13`/`11.0.22` -> `11.0.33` (termasuk override `editorconfig@3.0.2 -> minimatch`), `@isaacs/nonrecursive-glob-match` `1.1.10` -> `1.1.15`, `brace-expansion` `5.1.4` -> `5.1.6`. Ini menutup advisory minimatch `GHSA-p9q2-3w37-w9wr`, `GHSA-69rp-mmxg-f33g`, dan `GHSA-x3pc-7mcg-p4r2`.
  - Override `@capacitor/cli -> tar` `8.1.9` -> `8.2.5` (menutup `GHSA-q375-c72j-q2hj` dan `GHSA-h4px-73qx-fmc4` pada tar 8.2.0-8.2.1).
  - `npm audit fix` penuh tidak diterapkan: dry-run-nya menaikkan `js-beautify` `2.0.3` -> `2.1.0`, `editorconfig` `3.0.2` -> `4.0.3` (major; Node `>=22`), `commander` `14.0.3` -> `15.1.0` (major; Node `>=22.12`), menambah `verkit@0.5.0`, mematahkan kunci override `editorconfig@3.0.2` dan kompatibilitas Node 20 CI (`.github/workflows/tests.yml`), serta tetap tidak menutup `domutils`/`glob`. Perubahan tersebut tidak diterapkan.
- Hasil setelah patch aman (2027-01-02):
  - `npm audit` penuh: 8 temuan (4 high, 4 moderate, 0 low). Empat high adalah rantai dev-only `domutils` di bawah; empat moderate adalah rantai `glob` (`blade-formatter`, `glob`, `js-beautify`, `rimraf`) via `GHSA-ph72-6qx5-m2gq` (moderate) dan `GHSA-w4g8-mp59-hhc3` (low, terhitung pada paket `glob` moderate). `npm audit --audit-level=high` exit `1` karena rantai dev high.
  - `npm audit --omit=dev`: 2 temuan (2 moderate: `glob`, `rimraf`; 0 high, 0 low); `npm audit --omit=dev --audit-level=high` exit `0`.
- Advisory `domutils` yang tersisa (5 entri: 2 high, 3 moderate; rentang terdampak `<=4.0.2`): `GHSA-42h4-gpjh-8xhf` (high, CPU `removeSubsets()`), `GHSA-67qx-9g9r-35qr` (high, penggandaan media `getFeed()`), `GHSA-f3vc-4w2g-4762`, `GHSA-5pwf-qwq7-cwxj`, `GHSA-pvqx-4ghw-x6gp` (moderate, stack overflow/CPU pada dokumen bersarang). Rantai dev-only: `@capacitor/assets@4.0.0` -> `node-html-parser@5.4.2` -> `css-select@4.3.0` -> `domutils@2.8.0`. `npm audit` menandai 4 paket rantai sebagai high (`@capacitor/assets`, `css-select`, `domutils`, `node-html-parser`); `fixAvailable: false` karena `@capacitor/assets@4.0.0` (versi terbaru) masih mengunci rantai lama. `domutils <=4.0.2` via `@capacitor/assets@4.0.0` adalah satu-satunya akar advisory high dengan `fixAvailable: false`.
- Rantai moderate `glob@14.0.9` berasal dari override `glob` di `package.json`; perbaikan memerlukan `glob >=15.0.14` (major bump) dan ditunda ke pembaruan dependensi besar tersendiri. Tidak ada advisory high produksi.
- Keputusan: jangan menekan advisory nyata dengan `audit-level`, override paksa lintas major, atau ignore di `composer.json`/workflow. Rantai `domutils` diterima sementara sebagai dev-only sampai `@capacitor/assets` merilis versi dengan rantai yang diperbaiki; evaluasi ulang saat pembaruan dependensi mingguan.

## Catatan PR rilis

- Tidak ada workflow auto-merge di `.github/workflows/`. PR rilis `#2321` digabung manual oleh maintainer (`autoMergeRequest: null`), bukan oleh automation; job `Dependency audit` saat itu berstatus gagal dan bukan required check. `npm audit --audit-level=high` penuh masih exit `1` karena rantai dev high `domutils` (tidak diubah sesuai kebijakan tanpa menekan advisory); `composer audit --locked` dan `npm audit --omit=dev --audit-level=high` hijau. Pastikan `Dependency audit` hijau dan tag/drill selesai sebelum merge PR rilis.
