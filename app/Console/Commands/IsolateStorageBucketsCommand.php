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

    protected $description = 'Salin aset branding publik (logo) ke disk publik dan verifikasi disk privat tetap tertutup';

    public function handle(): int
    {
        $source = (string) ($this->option('source') ?: config('filesystems.default'));
        $target = (string) $this->option('target');
        $dryRun = (bool) $this->option('dry-run');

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

                Storage::disk($target)->put($path, (string) Storage::disk($source)->get($path), ['visibility' => 'public']);
                $copied++;
                $this->line("• Disalin: {$path}");
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Gagal memproses ' . $path . ' (' . class_basename($exception) . ').');

                return self::FAILURE;
            }
        }

        $this->reportPrivateDisk($source);
        $label = $dryRun ? 'Akan disalin' : 'Disalin';
        $this->info("{$label}: {$copied}, sudah ada di disk publik: {$present}, tidak ditemukan: {$missing}. Berkas sumber tidak dihapus.");

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function brandingPaths(): array
    {
        $paths = [];

        $settingLogo = Setting::get('company_logo_path');
        if (is_string($settingLogo) && $settingLogo !== '') {
            $paths[] = $settingLogo;
        }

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
