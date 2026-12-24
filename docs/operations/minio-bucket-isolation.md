# Isolasi Bucket MinIO: Publik vs Privat

Runbook upgrade on-premise untuk memisahkan object storage menjadi dua kelas bucket (T5D-PR3, #1200).

| Kelas | Disk Laravel | Variabel `.env` | Isi | Akses anonim |
|-------|--------------|-----------------|-----|--------------|
| Privat | `s3`, `backups`, disk ekspor (`EXPORT_DISK=s3`) | `AWS_PRIVATE_BUCKET` (fallback `AWS_BUCKET`) | ekspor pajak, laporan direksi, bukti bayar, lampiran, gambar tanda tangan perusahaan, backup | **Tidak ada** (`mc anonymous set none`) |
| Publik | `public_assets` | `AWS_PUBLIC_BUCKET`, `AWS_PUBLIC_URL` | aset branding (logo & favicon perusahaan) | Unduh publik |

## Kompatibilitas

- Instalasi yang hanya menyetel `AWS_BUCKET` **tidak berubah**: disk privat dan publik sama-sama memakai bucket tersebut, `scripts/minio-bucket.sh` tetap mode satu bucket.
- Disk `s3` dan `public_assets` memakai `visibility` eksplisit (`private` / `public`).
- Cek kesehatan `object_storage` (`system-health:run`) tetap menguji disk default (bucket privat).
- **Cutover runtime (T5D-PR3b, #1215):** saat `UPLOADS_DISK=s3`, aplikasi menulis, menghapus, dan membangun URL aset branding (logo global, logo entitas perusahaan, favicon) langsung ke disk `public_assets` lewat `App\Support\BrandingStorage`. Atur `BRANDING_DISK` untuk memaksa disk lain; pada `local`/`public` aset tetap di disk unggahan. Header CSP `img-src` memuat origin disk default dan disk branding (tanpa duplikat dan tanpa wildcard), sehingga host/CDN `AWS_PUBLIC_URL` yang berbeda tetap boleh dimuat browser. Pindahkan aset lama dengan `storage:isolate-buckets` **sebelum** mengaktifkan bucket terisolasi.
- **Urutan aman:** `storage:isolate-buckets` boleh dijalankan lebih awal (hanya menyalin, tidak menghapus sumber). Penguncian `mc anonymous set none` pada bucket privat (dilakukan `scripts/minio-bucket.sh` saat mode terisolasi) baru boleh diaktifkan **bersamaan dengan** cutover pembacaan URL `public_assets`; bila dikunci lebih awal, logo/favicon aktif yang masih dibaca dari bucket privat terkena HTTP 403.

## Langkah upgrade

1. Cadangkan data MinIO dan `.env` (simpan di luar repo).
2. Tentukan nama bucket, contoh `perusahaan-private` dan `perusahaan-public`, lalu set di `.env`:

   ```dotenv
   AWS_PRIVATE_BUCKET=perusahaan-private
   AWS_PUBLIC_BUCKET=perusahaan-public
   AWS_PUBLIC_URL=https://storage.perusahaan.contoh/perusahaan-public
   ```

3. Buat bucket dan atur kebijakan akses (idempoten). **Langkah ini mengunci bucket privat (`anonymous none`); jalankan hanya bersamaan dengan cutover pembacaan URL `public_assets`**, bukan sebelumnya:

   ```bash
   bash scripts/minio-bucket.sh
   ```

4. Pindahkan data privat yang ada ke bucket privat baru dengan `mc mirror myminio/<bucket-lama> myminio/perusahaan-private` (tidak otomatis oleh aplikasi).
5. Pratinjau lalu salin aset branding ke bucket publik (aman dijalankan lebih awal, sebelum cutover; bucket publik harus sudah ada):

   ```bash
   ./vendor/bin/sail artisan storage:isolate-buckets --dry-run
   ./vendor/bin/sail artisan storage:isolate-buckets
   ```

   Command membaca `company_logo_path` dan `company_favicon_path` (Setting) serta `companies.logo_path`, hanya **menyalin** lewat stream (berkas sumber tidak dihapus, tidak pernah menulis berkas 0-byte), aman diulang, mengembalikan exit code gagal bila ada berkas yang gagal disalin atau nama disk tidak terdaftar, dan melaporkan bila disk privat tidak berkunci `visibility=private`. Bila kedua disk masih memakai bucket yang sama, command tidak melakukan apa pun. Gambar tanda tangan (`companies.pdf_signature_path`) tidak pernah disalin ke bucket publik.
6. Muat ulang konfigurasi (`config:clear`), lalu jalankan `system-health:run` dan pastikan `object_storage` hijau.
7. Verifikasi dari luar: URL objek di bucket privat harus ditolak (403) tanpa tanda tangan; URL logo/favicon di bucket publik terbuka.

## Rollback

Hapus `AWS_PRIVATE_BUCKET`/`AWS_PUBLIC_BUCKET` dari `.env`, jalankan `config:clear`. Berkas sumber tidak pernah dihapus oleh command, sehingga aplikasi kembali memakai `AWS_BUCKET`.
