<?php

declare(strict_types=1);

namespace App\Support\Mail;

use App\Models\Setting;
use Illuminate\Support\Facades\Mail;

/**
 * Menerapkan SMTP dari Pengaturan admin ke konfigurasi mail Laravel.
 *
 * Provider memanggilnya sekali saat aplikasi boot. Worker Octane hidup lebih lama dari satu request, jadi pengirim yang
 * butuh nilai terbaru memanggil {@see apply()} lagi tepat sebelum mengirim.
 */
final class OutgoingMailSettings
{
    private const CONFIG_KEYS = [
        'mail_host' => 'mail.mailers.smtp.host',
        'mail_port' => 'mail.mailers.smtp.port',
        'mail_username' => 'mail.mailers.smtp.username',
        'mail_password' => 'mail.mailers.smtp.password',
        'mail_encryption' => 'mail.mailers.smtp.encryption',
        'mail_from_address' => 'mail.from.address',
        'mail_from_name' => 'mail.from.name',
    ];

    private const LOOPBACK_HOSTS = ['127.0.0.1', 'localhost', '::1'];

    /** Alamat pengirim bawaan `.env.example` dan `.env.production.example`; bukan alamat perusahaan mana pun. */
    private const PLACEHOLDER_SENDERS = ['hello@example.com', 'no-reply@example.com'];

    /** Transport yang tidak pernah mengirim email ke penerima. */
    private const NON_DELIVERING_TRANSPORTS = ['log', 'array'];

    public static function apply(): void
    {
        $settings = cache()->remember('app.mail_settings', 3600, static function (): array {
            $values = [];
            foreach (array_keys(self::CONFIG_KEYS) as $key) {
                $values[$key] = Setting::get($key);
            }

            return array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== '');
        });

        if ($settings === [] || self::usesLoopbackHost($settings)) {
            return;
        }

        // Force default mailer to smtp to ensure database settings are used
        config(['mail.default' => 'smtp']);

        foreach (self::CONFIG_KEYS as $settingKey => $configKey) {
            if (isset($settings[$settingKey])) {
                config([$configKey => $settings[$settingKey]]);
            }
        }

        // Mailer yang sudah dibuat menyimpan host dan kredensial lama.
        Mail::purge('smtp');
    }

    /**
     * Apakah email benar-benar akan dikirim: mailer log/array dan nilai bawaan yang belum diganti dianggap belum siap.
     */
    public static function canDeliver(): bool
    {
        return self::mailerCanDeliver((string) config('mail.default'));
    }

    /**
     * Apakah mailer ini SMTP yang belum disiapkan: host kosong, atau alamat pengirim masih nilai bawaan.
     *
     * Berbeda dari kebalikan {@see canDeliver()}: mailer log/array tidak termasuk, karena keduanya tidak pernah gagal.
     *
     * @param  string|null  $mailer  mailer yang terikat pada email; null berarti mailer default
     */
    public static function isUnconfiguredSmtp(?string $mailer = null): bool
    {
        $mailer = $mailer ?: (string) config('mail.default');

        return config("mail.mailers.{$mailer}.transport") === 'smtp' && ! self::mailerCanDeliver($mailer);
    }

    private static function mailerCanDeliver(string $mailer): bool
    {
        $transport = config("mail.mailers.{$mailer}.transport");
        $sender = strtolower(trim((string) config('mail.from.address')));

        if ($transport === null || in_array($transport, self::NON_DELIVERING_TRANSPORTS, true)) {
            return false;
        }

        if ($transport === 'smtp' && blank(config("mail.mailers.{$mailer}.host")) && blank(config("mail.mailers.{$mailer}.url"))) {
            return false;
        }

        return $sender !== '' && ! in_array($sender, self::PLACEHOLDER_SENDERS, true);
    }

    /**
     * A loopback mail host is the seed placeholder, never a real mail server.
     *
     * The smtp settings row is created by migration with 127.0.0.1:2525 defaults and
     * is meant to be replaced by an admin. Until then, forcing the smtp mailer makes
     * every outgoing mail fail with a transport error, so the env mailer is kept.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function usesLoopbackHost(array $settings): bool
    {
        return in_array(strtolower(trim((string) ($settings['mail_host'] ?? ''))), self::LOOPBACK_HOSTS, true);
    }
}
