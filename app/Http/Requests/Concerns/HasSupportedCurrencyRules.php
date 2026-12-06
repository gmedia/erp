<?php

namespace App\Http\Requests\Concerns;

use App\Models\Currency;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

trait HasSupportedCurrencyRules
{
    /**
     * Get validation rules for a transactional `currency` field.
     *
     * Daftar mata uang = whitelist konfigurasi (selalu memuat IDR) ditambah mata uang master
     * yang `is_active = true`. Tidak di-cache statik: Octane/Swoole dan proses yang mengaktifkan
     * mata uang di tengah eksekusi harus langsung melihat perubahan.
     *
     * @return array<int, string|object>
     */
    protected function supportedCurrencyRules(): array
    {
        return [
            'string',
            'size:3',
            Rule::in($this->supportedTransactionCurrencies()),
        ];
    }

    /**
     * @return list<string>
     */
    private function supportedTransactionCurrencies(): array
    {
        /** @var array<int, string> $configured */
        $configured = config('app.supported_transaction_currencies', [Currency::BASE_IDR]);

        $codes = [Currency::BASE_IDR, ...$configured];

        if (Schema::hasTable('currencies')) {
            $codes = [
                ...$codes,
                ...Currency::query()->where('is_active', true)->pluck('code')->all(),
            ];
        }

        $normalized = array_map(
            static fn (mixed $code): string => strtoupper(trim((string) $code)),
            $codes,
        );

        return array_values(array_unique(array_filter($normalized, static fn (string $code): bool => $code !== '')));
    }
}
