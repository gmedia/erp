<?php

namespace App\Models;

use App\Models\Concerns\LogsFinancialActivity;
use App\Services\SocialAuth\SocialLoginPolicy;
use Database\Factories\SettingFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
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
        cache()->forget('app.company_name');
        cache()->forget('app.favicon');
        cache()->forget('app.mail_settings');
        cache()->forget(SocialLoginPolicy::CACHE_KEY);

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
