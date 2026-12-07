<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Cast terenkripsi yang tahan terhadap ciphertext rusak (UU PDP, #1035).
 *
 * Meniru perilaku `Setting::decryptValue()`:
 * - Set: string kosong dinormalisasi menjadi null dan tidak dienkripsi.
 * - Get: ciphertext yang tidak bisa didekripsi (APP_KEY berubah, data rusak) dibaca sebagai null
 *   dan dilaporkan, bukan melempar exception sehingga tidak menghasilkan HTTP 500.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class SafeEncryptedString implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString((string) $value);
        } catch (DecryptException $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $plain = $value === null ? '' : (string) $value;

        return $plain === '' ? null : Crypt::encryptString($plain);
    }
}
