<?php

namespace App\Models;

use App\Models\Concerns\LogsFinancialActivity;
use App\Services\SocialAuth\SocialLoginPolicy;
use Database\Factories\SettingFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @property int $id
 * @property string $group
 * @property string $key
 * @property string|null $value
 * @property string $type
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Database\Factories\SettingFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereGroup($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Setting whereValue($value)
 *
 * @mixin \Eloquent
 */
class Setting extends Model
{
    /** @use HasFactory<SettingFactory> */
    use HasFactory, LogsFinancialActivity;

    public const SHARED_SETTINGS_CACHE_KEY = 'app.shared_settings';

    public const SHARED_SETTINGS_VERSION_KEY = 'app.shared_settings_version';

    /**
     * Canonical settings batch used by the `/api/me` bootstrap payload.
     *
     * @var list<string>
     */
    public const SHARED_SETTINGS_KEYS = [
        'company_name',
        'company_logo_path',
        'theme_preset',
        'currency',
        'date_format',
        'number_format_decimal',
        'number_format_thousand',
        'number_format_hide_decimal',
        'contextual_help_enabled',
    ];

    private const SHARED_SETTINGS_CACHE_TTL_SECONDS = 300;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'group',
        'key',
        'value',
        'type',
    ];

    /**
     * Get a setting value by key.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = static::where('key', $key)->first();

        if (! $setting) {
            return $default;
        }

        return static::castValue($setting->value, $setting->type);
    }

    /**
     * Fetch several settings in a single cached query.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function getManyCached(array $keys = self::SHARED_SETTINGS_KEYS): array
    {
        $keys = array_values(array_unique($keys));

        if ($keys === []) {
            return [];
        }

        $version = self::sharedSettingsCacheVersion();
        $cached = self::readSharedSettingsCache($version);

        if ($cached === null) {
            $values = self::loadSettingValues($keys);
            self::writeSharedSettingsCache($version, $values);

            /** @var array<string, mixed> $result */
            $result = array_intersect_key($values, array_flip($keys));

            return $result;
        }

        $missing = array_values(array_diff($keys, array_keys($cached)));

        if ($missing !== []) {
            $cached = array_merge($cached, self::loadSettingValues($missing));
            self::writeSharedSettingsCache($version, $cached);
        }

        /** @var array<string, mixed> $result */
        $result = array_intersect_key($cached, array_flip($keys));

        return $result;
    }

    public static function clearSharedCache(): void
    {
        // Rotate the generation before forgetting so any in-flight reader that
        // already loaded stale rows can never publish them as the current cache.
        Cache::forever(self::SHARED_SETTINGS_VERSION_KEY, Str::uuid()->toString());
        Cache::forget(self::SHARED_SETTINGS_CACHE_KEY);
        Cache::forget('app.company_name');
        Cache::forget('app.favicon');
        Cache::forget('app.mail_settings');
        Cache::forget(SocialLoginPolicy::CACHE_KEY);
    }

    /**
     * Set a setting value by key.
     */
    public static function set(string $key, mixed $value): Setting
    {
        $setting = static::where('key', $key)->first();

        if (! $setting) {
            throw new InvalidArgumentException("Setting key [{$key}] does not exist.");
        }

        $setting->update([
            'value' => static::serializeValue($value, $setting->type),
        ]);

        // Clear application caches
        self::clearSharedCache();

        return $setting->fresh();
    }

    /**
     * Get all settings grouped by their group.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getGrouped(): array
    {
        $settings = static::all();

        $grouped = [];
        foreach ($settings as $setting) {
            $grouped[$setting->group][$setting->key] = static::castValue($setting->value, $setting->type);
        }

        return $grouped;
    }

    /**
     * Get all settings for a specific group.
     *
     * @return array<string, mixed>
     */
    public static function getByGroup(string $group): array
    {
        $settings = static::where('group', $group)->get();

        $result = [];
        foreach ($settings as $setting) {
            $result[$setting->key] = static::castValue($setting->value, $setting->type);
        }

        return $result;
    }

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            self::clearSharedCache();

            if (DB::transactionLevel() > 0) {
                DB::afterCommit(static function (): void {
                    self::clearSharedCache();
                });
                DB::afterRollBack(static function (): void {
                    self::clearSharedCache();
                });
            }
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }

    /**
     * Cast value based on type.
     */
    protected static function castValue(?string $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'integer' => (int) $value,
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode($value, true),
            'encrypted' => static::decryptValue($value),
            default => $value,
        };
    }

    /**
     * Serialize value for storage.
     */
    protected static function serializeValue(mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'boolean' => $value ? '1' : '0',
            'json' => json_encode($value),
            'encrypted' => static::encryptValue($value),
            default => (string) $value,
        };
    }

    /**
     * String kosong dinormalisasi menjadi null: tidak pernah dienkripsi, dan tidak
     * didekripsi (Crypt::decryptString('') melempar DecryptException).
     */
    protected static function encryptValue(mixed $value): ?string
    {
        $plain = (string) $value;

        return $plain === '' ? null : Crypt::encryptString($plain);
    }

    /**
     * Nilai terenkripsi yang tidak bisa didekripsi (APP_KEY berubah, data rusak) dibaca
     * sebagai null, bukan melempar exception ke halaman.
     */
    protected static function decryptValue(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $exception) {
            report($exception);

            return null;
        }
    }

    private static function sharedSettingsCacheVersion(): string
    {
        $version = Cache::get(self::SHARED_SETTINGS_VERSION_KEY);

        if (is_string($version) && $version !== '') {
            return $version;
        }

        return is_int($version) ? (string) $version : '0';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readSharedSettingsCache(string $version): ?array
    {
        $cached = Cache::get(self::SHARED_SETTINGS_CACHE_KEY);

        if (! is_array($cached)
            || ($cached['version'] ?? null) !== $version
            || ! is_array($cached['values'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $values */
        $values = $cached['values'];

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function writeSharedSettingsCache(string $version, array $values): void
    {
        // Skip the write when clearSharedCache() rotated the version while this
        // reader was loading rows. Even if the rotation lands right after this
        // check, the payload carries the old version and is rejected on read.
        if (self::sharedSettingsCacheVersion() !== $version) {
            return;
        }

        Cache::put(
            self::SHARED_SETTINGS_CACHE_KEY,
            [
                'version' => $version,
                'values' => $values,
            ],
            now()->addSeconds(self::SHARED_SETTINGS_CACHE_TTL_SECONDS),
        );
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function loadSettingValues(array $keys): array
    {
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = null;
        }

        foreach (static::query()->whereIn('key', $keys)->get() as $setting) {
            $values[$setting->key] = static::castValue($setting->value, $setting->type);
        }

        return $values;
    }

    /**
     * Setting dengan key berisi kata rahasia tidak boleh masuk audit log (nilai lama/baru).
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        $excluded = self::defaultAuditExcludedAttributes();

        if (preg_match('/password|secret|token|api_?key|credential/i', (string) $this->key) === 1) {
            $excluded[] = 'value';
        }

        return $excluded;
    }
}
