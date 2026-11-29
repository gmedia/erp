<?php

use App\Actions\SecurityLogs\DetectFailedLoginBurstAction;
use App\Actions\SecurityLogs\PruneSecurityLogsAction;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Memastikan semua key yang disimpan form Pengaturan Admin ada di tabel settings (issue #676).
 *
 * Setting::set() tidak membuat key baru dan AdminSettingController menyimpan semua key dalam satu
 * transaksi, jadi satu key yang hilang menggagalkan seluruh penyimpanan. Key umum/regional selama
 * ini hanya dibuat oleh SettingSampleDataSeeder (data demo) dan key autentikasi oleh
 * AuthenticationSettingSeeder; instalasi yang tidak menjalankan seeder itu tidak pernah bisa
 * menyimpan Pengaturan Admin.
 *
 * Nilai awal sama dengan nilai yang dipakai kode saat key belum ada. Satu pengecualian:
 * `currency` kosong dibaca frontend sebagai IDR tetapi export Excel tanpa simbol; diisi IDR
 * agar export mengikuti tampilan aplikasi. Idempoten: baris yang sudah ada tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->defaults() as [$group, $key, $value, $type]) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => $group, 'value' => $value, 'type' => $type],
            );
        }

        cache()->forget('app.company_name');
    }

    public function down(): void
    {
        // Tidak menghapus: baris ini mungkin sudah diisi pengguna atau dibuat oleh seeder.
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function defaults(): array
    {
        $social = config('social_login.defaults', []);
        $flag = fn (string $key, bool $fallback): string => ($social[$key] ?? $fallback) ? '1' : '0';

        return [
            // Pemanggil memakai config('app.name') bila company_name kosong.
            ['general', 'company_name', (string) config('app.name', ''), 'string'],
            ['general', 'company_address', '', 'string'],
            ['general', 'company_phone', '', 'string'],
            ['general', 'company_email', '', 'string'],

            // Sama dengan default yang dikirim AuthController ke frontend.
            ['regional', 'currency', 'IDR', 'string'],
            ['regional', 'date_format', 'd/m/Y', 'string'],
            ['regional', 'number_format_decimal', ',', 'string'],
            ['regional', 'number_format_thousand', '.', 'string'],

            // Sama dengan AuthenticationSettingSeeder / SocialLoginPolicy.
            ['authentication', 'social_login_enabled', $flag('enabled', true), 'boolean'],
            ['authentication', 'social_login_jit_provisioning', $flag('jit_provisioning', false), 'boolean'],
            ['authentication', 'social_login_auto_link_by_email', $flag('auto_link_by_email', false), 'boolean'],
            ['authentication', 'social_login_allow_personal', $flag('allow_personal', false), 'boolean'],
            ['authentication', 'password_login_enabled', $flag('password_login_enabled', true), 'boolean'],
            ['authentication', 'social_login_allowed_domains', (string) json_encode($social['allowed_domains'] ?? []), 'json'],
            ['authentication', 'social_login_allowed_tenants', (string) json_encode($social['allowed_tenants'] ?? []), 'json'],

            ['security', 'security_log_retention_days', (string) PruneSecurityLogsAction::DEFAULT_RETENTION_DAYS, 'integer'],
            ['security', 'security_log_failed_login_threshold', (string) DetectFailedLoginBurstAction::DEFAULT_THRESHOLD, 'integer'],
            ['security', 'security_log_failed_login_window_minutes', (string) DetectFailedLoginBurstAction::DEFAULT_WINDOW_MINUTES, 'integer'],
        ];
    }
};
