<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\User;
use App\Services\Operations\CoaIndustryPresetCatalog;
use App\Services\Operations\CompanyBootstrapService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @phpstan-import-type BootstrapInput from CompanyBootstrapService
 */
class BootstrapCompanyCommand extends Command
{
    /**
     * Akun demo yang dibuat seeder dengan kata sandi bawaan `password`.
     *
     * @var list<string>
     */
    private const DEMO_ACCOUNTS = [
        'rina.kartika@example.com',
        'admin@example.com',
        'manager.hr@example.com',
        'director.finance@example.com',
        'staff.it@example.com',
    ];

    protected $signature = 'erp:bootstrap-company
        {--name= : Nama legal perusahaan}
        {--tax-id= : NPWP atau nomor identitas pajak}
        {--currency=IDR : Kode mata uang ISO 3 huruf kapital}
        {--branch-name=Kantor Pusat : Nama cabang pusat}
        {--warehouse-name=Gudang Utama : Nama gudang utama}
        {--warehouse-code=WH-MAIN : Kode gudang utama}
        {--industry=general : Preset COA industri (general|trading|services|manufacturing)}
        {--fiscal-year= : Tahun fiskal 4 digit (default tahun berjalan)}
        {--admin-email= : Email administrator pertama}
        {--admin-name=Administrator : Nama administrator pertama}
        {--password-stdin : Baca password administrator dari STDIN}
        {--password-env= : Nama environment variable berisi password administrator}
        {--skip-tax-rules : Lewati pembuatan aturan pajak bawaan}
        {--json : Keluarkan ringkasan JSON tanpa rahasia}
        {--force : Konfirmasi bootstrap pada lingkungan production tanpa prompt}';

    protected $description = 'Bootstrap perusahaan pertama kali (zero-migration, idempoten, aman produksi).';

    public function handle(CompanyBootstrapService $service): int
    {
        try {
            $payload = $this->resolvePayload();
            $warnings = $this->collectWarnings($payload['admin_email']);
            $summary = $service->bootstrap($payload);
        } catch (InvalidArgumentException $exception) {
            return $this->renderFailure($exception->getMessage());
        }

        if ((bool) $this->option('json')) {
            $jsonPayload = [...$summary, 'warnings' => $warnings];
            $json = json_encode(
                $jsonPayload,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );

            $this->output->writeln($json, OutputInterface::OUTPUT_RAW);
        } else {
            $this->renderTextSummary($summary, $warnings);
        }

        return self::SUCCESS;
    }

    /**
     * @return BootstrapInput
     */
    private function resolvePayload(): array
    {
        $name = $this->requiredStringOption('name', '--name wajib diisi.');

        if (CompanyBootstrapService::isPlaceholderCompanyName($name)) {
            throw new InvalidArgumentException(
                'Nama perusahaan placeholder tidak diizinkan. Gunakan nama legal perusahaan yang sebenarnya.',
            );
        }

        $taxId = $this->requiredStringOption('tax-id', '--tax-id wajib diisi.');

        if (Str::length($taxId) > 50) {
            throw new InvalidArgumentException('--tax-id maksimal 50 karakter.');
        }

        $currency = trim((string) $this->option('currency'));

        if ($currency === '') {
            $currency = 'IDR';
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('--currency harus kode ISO 3 huruf kapital (mis. IDR, USD).');
        }

        $branchName = $this->requiredStringOption('branch-name', '--branch-name wajib diisi.');
        $warehouseName = $this->requiredStringOption('warehouse-name', '--warehouse-name wajib diisi.');
        $warehouseCode = $this->requiredStringOption('warehouse-code', '--warehouse-code wajib diisi.');
        $industry = strtolower(trim((string) $this->option('industry')));

        if (! in_array($industry, CoaIndustryPresetCatalog::SUPPORTED_INDUSTRIES, true)) {
            throw new InvalidArgumentException(
                'Industri tidak didukung. Gunakan salah satu: '
                . implode('|', CoaIndustryPresetCatalog::SUPPORTED_INDUSTRIES)
                . '.',
            );
        }

        $fiscalYear = $this->resolveFiscalYear();
        $adminEmail = $this->requiredStringOption('admin-email', '--admin-email wajib diisi.');

        if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('--admin-email harus berupa alamat email yang valid.');
        }

        $adminName = $this->requiredStringOption('admin-name', '--admin-name wajib diisi.');
        $password = $this->resolvePassword();

        $this->assertPermissionCatalogExists();
        $this->assertExistingUsersCompatible($adminEmail);
        $this->confirmProductionMode();

        return [
            'name' => $name,
            'tax_id' => $taxId,
            'currency' => $currency,
            'branch_name' => $branchName,
            'warehouse_name' => $warehouseName,
            'warehouse_code' => $warehouseCode,
            'industry' => $industry,
            'fiscal_year' => $fiscalYear,
            'admin_email' => $adminEmail,
            'admin_name' => $adminName,
            'password' => $password,
            'skip_tax_rules' => (bool) $this->option('skip-tax-rules'),
        ];
    }

    private function resolveFiscalYear(): int
    {
        $raw = trim((string) $this->option('fiscal-year'));

        if ($raw === '') {
            return (int) date('Y');
        }

        if (preg_match('/^\d{4}$/', $raw) !== 1) {
            throw new InvalidArgumentException('--fiscal-year harus berupa tahun 4 digit.');
        }

        $year = (int) $raw;

        if ($year < 1) {
            throw new InvalidArgumentException('--fiscal-year tidak valid.');
        }

        return $year;
    }

    private function resolvePassword(): string
    {
        $useStdin = (bool) $this->option('password-stdin');
        $envName = trim((string) $this->option('password-env'));

        if ($useStdin && $envName !== '') {
            throw new InvalidArgumentException(
                'Gunakan salah satu --password-stdin atau --password-env, bukan keduanya.',
            );
        }

        if ($useStdin) {
            $password = $this->readPasswordFromStdin();
        } elseif ($envName !== '') {
            $password = $this->readPasswordFromEnv($envName);
        } elseif ($this->isInteractiveSession()) {
            $first = (string) $this->secret('Password administrator (minimal 12 karakter)');
            $second = (string) $this->secret('Ulangi password administrator');

            if ($first !== $second) {
                throw new InvalidArgumentException('Konfirmasi password tidak cocok.');
            }

            $password = $first;
        } else {
            throw new InvalidArgumentException(
                'Password administrator wajib diberikan melalui --password-stdin, --password-env, atau prompt interaktif.',
            );
        }

        if (trim($password) === '') {
            throw new InvalidArgumentException('Password administrator tidak boleh kosong.');
        }

        if (Str::length($password) < 12) {
            throw new InvalidArgumentException('Password administrator minimal 12 karakter.');
        }

        return $password;
    }

    private function readPasswordFromStdin(): string
    {
        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;

        if (! is_resource($stream)) {
            $stream = fopen('php://stdin', 'r');
        }

        if (! is_resource($stream)) {
            throw new InvalidArgumentException('Gagal membaca password dari STDIN.');
        }

        $raw = stream_get_contents($stream);

        if (! is_string($raw)) {
            throw new InvalidArgumentException('Gagal membaca password dari STDIN.');
        }

        $password = preg_replace('/\r?\n\z/', '', $raw);

        return is_string($password) ? $password : $raw;
    }

    private function readPasswordFromEnv(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Nama environment variable --password-env tidak valid.');
        }

        $value = getenv($name);

        if ($value === false || $value === '') {
            $candidate = $_ENV[$name] ?? $_SERVER[$name] ?? null;
            $value = is_string($candidate) ? $candidate : '';
        }

        if ($value === '') {
            throw new InvalidArgumentException("Environment variable [{$name}] tidak ditemukan atau kosong.");
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function collectWarnings(string $email): array
    {
        if (in_array(strtolower(trim($email)), self::DEMO_ACCOUNTS, true)) {
            return [
                'Email administrator cocok dengan akun demo bawaan (default credentials). Segera ganti password setelah login.',
            ];
        }

        return [];
    }

    private function assertPermissionCatalogExists(): void
    {
        if (Permission::query()->count() === 0) {
            throw new InvalidArgumentException(
                'Master izin kosong. Jalankan PermissionSeeder terlebih dahulu (php artisan db:seed --class=PermissionSeeder).',
            );
        }
    }

    private function assertExistingUsersCompatible(string $adminEmail): void
    {
        $target = strtolower(trim($adminEmail));
        $existing = User::query()
            ->pluck('email')
            ->map(static fn ($email): string => strtolower(trim((string) $email)))
            ->filter(static fn (string $email): bool => $email !== '')
            ->unique()
            ->values();

        if ($existing->isEmpty()) {
            return;
        }

        $others = $existing
            ->reject(static fn (string $email): bool => $email === $target)
            ->values();

        if ($others->isNotEmpty()) {
            throw new InvalidArgumentException(
                'Instalasi sudah memiliki pengguna aktif lain; bootstrap dibatalkan untuk mencegah penimpaan data produksi.',
            );
        }
    }

    private function confirmProductionMode(): void
    {
        if (! app()->environment('production') || (bool) $this->option('force')) {
            return;
        }

        if (! $this->isInteractiveSession()) {
            throw new InvalidArgumentException(
                'Lingkungan production memerlukan --force atau konfirmasi interaktif.',
            );
        }

        if (! $this->confirm('Lingkungan production terdeteksi. Lanjutkan bootstrap perusahaan?', false)) {
            throw new InvalidArgumentException('Bootstrap dibatalkan pada lingkungan production.');
        }
    }

    private function isInteractiveSession(): bool
    {
        return $this->input->isInteractive() && ! (bool) $this->option('json');
    }

    private function requiredStringOption(string $name, string $message): string
    {
        $value = trim((string) $this->option($name));

        if ($value === '') {
            throw new InvalidArgumentException($message);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<string>  $warnings
     */
    private function renderTextSummary(array $summary, array $warnings): void
    {
        $this->info('Company bootstrap selesai.');
        $this->line(sprintf(
            'Company: %s (%s)',
            $this->scalarText($summary, ['company', 'name']),
            $this->scalarText($summary, ['company', 'ulid']),
        ));
        $this->line(sprintf(
            'Branch: %s (%s)',
            $this->scalarText($summary, ['branch', 'name']),
            $this->scalarText($summary, ['branch', 'ulid']),
        ));
        $this->line(sprintf(
            'Warehouse: %s [%s] (%s)',
            $this->scalarText($summary, ['warehouse', 'name']),
            $this->scalarText($summary, ['warehouse', 'code']),
            $this->scalarText($summary, ['warehouse', 'ulid']),
        ));
        $this->line(sprintf(
            'Fiscal year: %s (%s)',
            $this->scalarText($summary, ['fiscal_year', 'name']),
            $this->scalarText($summary, ['fiscal_year', 'status']),
        ));
        $this->line(sprintf(
            'COA version: %s [%s] (%s accounts)',
            $this->scalarText($summary, ['coa_version', 'name']),
            $this->scalarText($summary, ['coa_version', 'status']),
            $this->scalarText($summary, ['account_count']),
        ));
        $this->line(sprintf(
            'Tax rules: %s',
            $this->scalarText($summary, ['tax_rule_count']),
        ));
        $this->line(sprintf(
            'Administrator: %s (%s permissions)',
            $this->scalarText($summary, ['admin_email']),
            $this->scalarText($summary, ['permission_count']),
        ));
        $this->line(sprintf(
            'Go-Live Readiness: %s (%s/%s)',
            $this->scalarText($summary, ['go_live_readiness', 'overall_status']),
            $this->scalarText($summary, ['go_live_readiness', 'score']),
            $this->scalarText($summary, ['go_live_readiness', 'max_score']),
        ));

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $path
     */
    private function scalarText(array $data, array $path, string $default = '-'): string
    {
        $value = $data;

        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return $default;
            }

            $value = $value[$key];
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : $default;
    }

    private function renderFailure(string $message): int
    {
        if ((bool) $this->option('json')) {
            $json = json_encode(
                ['status' => 'failed', 'error' => $message],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );

            $this->output->writeln($json, OutputInterface::OUTPUT_RAW);
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
