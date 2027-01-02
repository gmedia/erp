# Catatan Audit Dependensi (Composer & npm)

Catatan baseline audit dependensi per 2027-01-02 (`main @ 520a3ea95`, `v3.10.1`). Dokumen ini mencatat advisory yang tersisa, alasan penerimaan, dan cara verifikasi tanpa menekan advisory keamanan nyata.

## Composer

- `composer audit --locked` (langkah CI `Dependency audit`) melaporkan 1 advisory: `spomky-labs/cbor-php` `3.5.0`, severity medium, `PKSA-mrw2-86qh-r9n4` / `GHSA-g5f9-xc77-6mhq` - `decode()` pada map bersarang melalui key dapat menghabiskan CPU/memori. Rentang terdampak `>=3.4.2,<3.4.5|>=3.5.0,<3.5.2`.
- Perbaikan patch `3.5.2` tersedia dan kompatibel dengan batasan `web-auth/webauthn-lib` (`^3.4`). Lock di-update `3.5.0 -> 3.5.2` tanpa perubahan kode aplikasi; `composer audit` dan `composer audit --locked` sekarang `0` advisory.
- `composer audit` tanpa `--locked` memeriksa `vendor/` yang terpasang. Setelah lock berubah, jalankan `composer install` (atau pakai `--locked` seperti CI) agar vendor tidak tertinggal di versi lama.

## npm

- `npm audit` penuh (2027-01-02) melaporkan 13 temuan (4 high, 7 moderate, 2 low). Temuan high berasal dari rantai pengembangan saja: `@capacitor/assets@4.0.0` (devDependency) -> `node-html-parser@5.4.2` -> `css-select@4.3.0` -> `domutils@2.8.0`.
- Advisory `domutils` yang terpasang saat ini 5 entri (2 high, 3 moderate; rentang terdampak `<=4.0.2`): `GHSA-42h4-gpjh-8xhf` (high, CPU `removeSubsets()`), `GHSA-67qx-9g9r-35qr` (high, penggandaan media `getFeed()`), `GHSA-f3vc-4w2g-4762`, `GHSA-5pwf-qwq7-cwxj`, `GHSA-pvqx-4ghw-x6gp` (moderate, stack overflow/CPU pada dokumen bersarang). `npm audit` menandai 4 paket rantai sebagai high (`@capacitor/assets`, `css-select`, `domutils`, `node-html-parser`); `fixAvailable: false` karena `@capacitor/assets@4.0.0` masih mengunci rantai lama.
- `npm audit --omit=dev` tidak memuat `domutils`/`css-select`/`node-html-parser`/`@capacitor/assets` - advisory tersebut sepenuhnya dev-only. Namun `npm audit --omit=dev` per 2027-01-02 tetap melaporkan 6 temuan (2 low, 4 moderate) lewat dependency produksi `@capacitor/cli@8.7.2` (`tar`, `glob`, `minimatch`, `rimraf`, `@isaacs/nonrecursive-glob-match`), semuanya `fixAvailable: true`; tidak ada high, sehingga `npm audit --omit=dev --audit-level=high` exit `0`, sedangkan `npm audit --audit-level=high` penuh exit `1` karena rantai dev high.
- Keputusan: jangan menekan advisory nyata dengan `audit-level`, override paksa lintas major, atau ignore di `composer.json`/workflow. Rantai `domutils` diterima sementara sebagai dev-only sampai `@capacitor/assets` merilis versi dengan rantai yang diperbaiki; evaluasi ulang saat pembaruan dependensi mingguan.

## Catatan PR rilis

- Tidak ada workflow auto-merge di `.github/workflows/`. PR rilis `#2321` digabung manual oleh maintainer (`autoMergeRequest: null`), bukan oleh automation; job `Dependency audit` saat itu berstatus gagal dan bukan required check. Pastikan `Dependency audit` hijau dan tag/drill selesai sebelum merge PR rilis.
