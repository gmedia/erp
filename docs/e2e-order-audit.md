# Audit ketergantungan urutan E2E — batch 2 (#712)

Metode: setiap test dijalankan **sendirian** setelah seed segar. `scripts/e2e-full.sh`
menjalankan `global-setup` (`migrate:fresh` + `db:seed`) pada setiap invokasi, sehingga
test diperlakukan seperti test pertama di shard. Perintah yang dipakai:

```bash
APP_ADMIN=admin@example.com bash scripts/e2e-full.sh <spec> --grep "<judul test>"
```

Playwright berjalan 1 worker dengan `--retries=1`; log per test disimpan di
`/tmp/opencode/e2e-b2/<nama>.log`. Test dinyatakan bergantung urutan bila lulus pada
urutan normal tetapi merah saat dijalankan sendirian.

## Hasil batch 2

| # | Berkas | Test dijalankan sendirian (`--grep`) | Hasil |
|---|---|---|---|
| 1 | `tests/e2e/users/users.spec.ts` | `duplicate email` | 1 passed, flaky 0 |
| 2 | `tests/e2e/users/users.spec.ts` | `password required` | 1 passed, flaky 0 |
| 3 | `tests/e2e/admin-settings/admin-settings.spec.ts` | `can update general settings` | 1 passed, flaky 0 |
| 4 | `tests/e2e/admin-settings/admin-settings.spec.ts` | `navigate to Regional` | 1 passed, flaky 0 |
| 5 | `tests/e2e/admin-settings/admin-settings.spec.ts` | `uploaded logo appears` | 1 passed, flaky 0 |
| 6 | `tests/e2e/period-closings/period-closing-actions.spec.ts` | `penutupan tahunan` | 1 passed, flaky 0 |
| 7 | `tests/e2e/period-closings/period-closing-actions.spec.ts` | `lewat view modal` | 1 passed, flaky 0 |
| 8 | `tests/e2e/budgets/budget-actions.spec.ts` | `tidak melihat aksi approve/lock` | 1 passed, flaky 0 |
| 9 | `tests/e2e/security-logs/security-logs.spec.ts` | `export posts` | 1 passed, flaky 0 |
| 10 | `tests/e2e/security-logs/security-logs.spec.ts` | `id locale` | 1 passed, flaky 0 |
| 11 | `tests/e2e/system-health/system-health.spec.ts` | `kartu backup` | 1 passed, flaky 0 |
| 12 | `tests/e2e/system-health/system-health.spec.ts` | `tanpa permission` | 1 passed, flaky 0 |
| 13 | `tests/e2e/permissions/permissions.spec.ts` | `lihat-saja tidak melihat tombol Save` | 1 passed, flaky 0 |
| 14 | `tests/e2e/social-login/social-login.spec.ts` | `social redirect endpoint` | 1 passed, flaky 0 |
| 15 | `tests/e2e/entity-state-actions/asset-pipeline-lifecycle.spec.ts` | `active asset shows` | 1 passed, flaky 0 |
| 16 | `tests/e2e/assets/high-value-asset-registration.spec.ts` | `Step 2` | 2 passed, flaky 0 |
| 17 | `tests/e2e/dashboards/dashboard-totals.spec.ts` | `cards display numeric` | 1 passed, flaky 0 |
| 18 | `tests/e2e/mobile-update-prompt/mobile-update-prompt.spec.ts` | `stays quiet` | 1 passed, flaky 0 |
| 19 | `tests/e2e/vehicle-loans/vehicle-loans.spec.ts` | `no leftover English` | 1 passed, flaky 0 |

Catatan: pada baris 16, `--grep "Step 2"` juga cocok dengan judul Step 6 yang memuat
"step 2", sehingga dua test berjalan dan keduanya hijau.

Kesimpulan batch 2: **tidak ada test yang merah saat dijalankan sendirian** pada 19 test
di 13 berkas di atas, sehingga tidak ada berkas yang perlu diubah pada batch ini.

## Cakupan yang menunggu CI

- Seluruh shard E2E di CI (termasuk `tests/e2e/business-flows/*` yang dikecualikan dari
  E2E lokal).
- Folder modul penuh dan suite besar tidak dijalankan lokal pada batch ini.

Tidak ada perubahan UI pada batch ini; tidak ada klaim visual.
