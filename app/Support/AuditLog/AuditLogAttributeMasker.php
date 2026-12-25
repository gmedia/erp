<?php

namespace App\Support\AuditLog;

use Illuminate\Support\Collection;

/**
 * Masks sensitive attribute values in Spatie activity_log `attribute_changes` without mutating
 * the model or the Activity instance. Keys stay present so consumers see that the value changed.
 */
final class AuditLogAttributeMasker
{
    private const MASKED_KEYS = [
        'pdf_signature_path',
    ];

    private const PLACEHOLDER = '[hidden]';

    public static function mask(?Collection $changes): ?Collection
    {
        if ($changes === null) {
            return null;
        }

        /** @var array<string, mixed> $masked */
        $masked = self::maskValue($changes->all());

        return collect($masked);
    }

    private static function maskValue(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            $value = $value->all();
        }

        if (! is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, self::MASKED_KEYS, true)) {
                $value[$key] = self::PLACEHOLDER;
            } else {
                $value[$key] = self::maskValue($item);
            }
        }

        return $value;
    }
}
