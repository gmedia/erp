# Isolasi Bucket MinIO: Publik vs Privat

Runbook upgrade on-premise untuk memisahkan object storage menjadi dua kelas bucket (T5D-PR3, #1200).

| Kelas | Disk Laravel | Variabel `.env` | Isi | Akses anonim |
|-------|--------------|-----------------|-----|--------------|
| Privat | `s3`, `backups`, disk ekspor (`EXPORT_DISK=s3`) | `AWS_PRIVATE_BUCKET` (fallback `AWS_BUCKET`) | ekspor pajak, laporan direksi, bukti bayar, lampiran, backup | **Tidak ada** (`mc anonymous set none`) |
| Publik | `public_assets` | `AWS_PUBLIC_BUCKET`, `AWS_PUBLIC_URL` | aset branding (logo perusahaan) | Unduh publik |

## Kompatibilitas

- Instalasi yang hanya menyetel `AWS_BUCKET` **tidak berubah**: disk privat dan publik sama-sama memakai bucket tersebut, `scripts/minio-bucket.sh` tetap mode satu bucket.
- Disk `s3` dan `public_assets` memakai `visibility` eksplisit (`private` / `public`).
- Cek kesehatan `object_storage` (`system-health:run`) tetap menguji disk default (bucket privat).
- Catatan: path baca/tulis logo di aplikasi masih memakai disk default. Pemisahan penuh baru aman diaktifkan setelah slice lanjutan yang mengalihkan pembacaan URL logo ke `public_assets` dirilis; sampai saat itu jangan menutup anonymous pada bucket yang masih melayani logo.

## Langkah upgrade

1. Cadangkan data MinIO dan `.env` (simpan di luar repo).
2. Tentukan nama bucket, contoh `perusahaan-private` dan `perusahaan-public`, lalu set di `.env`:

   ```dotenv
   AWS_PRIVATE_BUCKET=perusahaan-private
   AWS_PUBLIC_BUCKET=perusahaan-public
   AWS_PUBLIC_URL=https://storage.perusahaan.contoh/perusahaan-public
   ```

3. Buat bucket dan atur kebijakan akses (idempoten):

   ```bash
   bash scripts/minio-bucket.sh
   ```

4. Pindahkan data privat yang ada ke bucket privat baru dengan `mc mirror myminio/<bucket-lama> myminio/perusahaan-private` (tidak otomatis oleh aplikasi).
5. Pratinjau lalu salin aset branding ke bucket publik:

   ```bash
   ./vendor/bin/sail artisan storage:isolate-buckets --dry-run
   ./vendor/bin/sail artisan storage:isolate-buckets
   ```

   Command membaca `company_logo_path` (Setting) dan `companies.logo_path`, hanya **menyalin** (berkas sumber tidak dihapus), aman diulang, dan melaporkan bila disk privat tidak berkunci `visibility=private`. Bila kedua disk masih memakai bucket yang sama, command tidak melakukan apa pun.
6. Muat ulang konfigurasi (`config:clear`), lalu jalankan `system-health:run` dan pastikan `object_storage` hijau.
7. Verifikasi dari luar: URL objek di bucket privat harus ditolak (403) tanpa tanda tangan; URL logo di bucket publik terbuka.

## Rollback

Hapus `AWS_PRIVATE_BUCKET`/`AWS_PUBLIC_BUCKET` dari `.env`, jalankan `config:clear`. Berkas sumber tidak pernah dihapus oleh command, sehingga aplikasi kembali memakai `AWS_BUCKET`.
