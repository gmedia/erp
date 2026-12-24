<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class IsolateStorageBucketsCommand extends Command
{
    protected $signature = 'storage:isolate-buckets
        {--dry-run : Tampilkan rencana tanpa menyalin berkas}
        {--source= : Disk privat sumber (default: filesystems.default)}
        {--target=public_assets : Disk publik tujuan aset branding}';

    protected $description = 'Salin aset branding publik (logo, favicon) ke disk publik dan verifikasi disk privat tetap tertutup';

    public function handle(): int
    {
        $source = (string) ($this->option('source') ?: config('filesystems.default'));
        $target = (string) $this->option('target');
        $dryRun = (bool) $this->option('dry-run');

        foreach ([$source, $target] as $diskName) {
            if (! is_array(config("filesystems.disks.{$diskName}"))) {
                $this->error("Disk '{$diskName}' tidak terdaftar di config/filesystems.php.");

                return self::FAILURE;
            }
        }

        if ($source === $target) {
            $this->error('Disk sumber dan tujuan identik; tidak ada yang perlu dipisahkan.');

            return self::FAILURE;
        }

        if ($this->sharesBucket($source, $target)) {
            $this->warn('Disk sumber dan tujuan memakai bucket yang sama (AWS_PUBLIC_BUCKET belum dipisah). Tidak ada berkas disalin.');
            $this->reportPrivateDisk($source);

            return self::SUCCESS;
        }

        $copied = 0;
        $present = 0;
        $missing = 0;
        $failed = 0;

        foreach ($this->brandingPaths() as $path) {
            try {
                if (Storage::disk($target)->exists($path)) {
                    $present++;

                    continue;
                }

                if (! Storage::disk($source)->exists($path)) {
                    $missing++;
                    $this->line("• Berkas tidak ditemukan di '{$source}': {$path}");

                    continue;
                }

                if ($dryRun) {
                    $this->line("• [dry-run] akan disalin: {$path}");
                    $copied++;

                    continue;
                }

                if ($this->copyFile($source, $target, $path)) {
                    $copied++;
                    $this->line("• Disalin: {$path}");
                } else {
                    $failed++;
                }
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Gagal memproses ' . $path . ' (' . class_basename($exception) . ').');

                return self::FAILURE;
            }
        }

        $this->reportPrivateDisk($source);

        if ($failed > 0) {
            $this->error("Gagal menyalin {$failed} berkas (disalin: {$copied}, sudah ada: {$present}, tidak ditemukan: {$missing}). Tidak ada berkas 0-byte yang ditulis; berkas sumber tidak dihapus.");

            return self::FAILURE;
        }

        $label = $dryRun ? 'Akan disalin' : 'Disalin';
        $this->info("{$label}: {$copied}, sudah ada di disk publik: {$present}, tidak ditemukan: {$missing}. Berkas sumber tidak dihapus.");

        return self::SUCCESS;
    }

    /**
     * Salin lewat stream. Disk S3 memakai `throw => false`, jadi get() mengembalikan null
     * dan put() mengembalikan false tanpa exception; keduanya wajib dicek eksplisit.
     */
    private function copyFile(string $source, string $target, string $path): bool
    {
        $stream = Storage::disk($source)->readStream($path);

        if (! is_resource($stream)) {
            $this->error("Gagal membaca berkas sumber '{$source}': {$path}");

            return false;
        }

        $options = ['visibility' => 'public'];
        if (str_ends_with(strtolower($path), '.svg')) {
            $options['ContentType'] = 'image/svg+xml';
        }

        try {
            $written = Storage::disk($target)->writeStream($path, $stream, $options);
        } finally {
            fclose($stream);
        }

        if ($written !== true || ! Storage::disk($target)->exists($path)) {
            $this->error("Gagal menulis berkas ke disk '{$target}': {$path}");

            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function brandingPaths(): array
    {
        $paths = [];

        foreach (['company_logo_path', 'company_favicon_path'] as $settingKey) {
            $settingPath = Setting::get($settingKey);
            if (is_string($settingPath) && $settingPath !== '') {
                $paths[] = $settingPath;
            }
        }

        // `pdf_signature_path` sengaja tidak ikut: gambar tanda tangan hanya boleh ada di disk privat (#2081).
        Company::query()
            ->whereNotNull('logo_path')
            ->where('logo_path', '!=', '')
            ->pluck('logo_path')
            ->each(function ($path) use (&$paths) {
                $paths[] = (string) $path;
            });

        return array_values(array_unique($paths));
    }

    private function sharesBucket(string $source, string $target): bool
    {
        $sourceBucket = config("filesystems.disks.{$source}.bucket");
        $targetBucket = config("filesystems.disks.{$target}.bucket");

        return is_string($sourceBucket) && $sourceBucket !== '' && $sourceBucket === $targetBucket;
    }

    private function reportPrivateDisk(string $source): void
    {
        $visibility = config("filesystems.disks.{$source}.visibility");

        if ($visibility === 'private') {
            $this->line("✓ Disk privat '{$source}' berkunci visibility=private.");

            return;
        }

        $this->warn("Disk '{$source}' tidak berkunci visibility=private (nilai: " . (is_string($visibility) ? $visibility : 'tidak diset') . ').');
    }
}
