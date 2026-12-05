<?php

namespace App\Services\Tax;

use App\Models\TaxRule;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Resolusi aturan pajak aktif pada tanggal (tax point) tertentu, dengan cache Valkey.
 *
 * Invalidasi memakai kunci berversi (counter `tax_rules:cache_version`) alih-alih cache tags
 * atau pemindaian KEYS, sehingga bekerja di semua driver cache dan stateless untuk Octane:
 * setiap mutasi menaikkan versi secara atomik, dan kunci lama dibiarkan kedaluwarsa oleh TTL.
 */
class TaxRuleLookupService
{
    public const VERSION_KEY = 'tax_rules:cache_version';

    public const TTL_SECONDS = 3600;

    /**
     * Aturan aktif yang berlaku pada tanggal, untuk satu grup pajak dan (opsional) jenis pajak.
     *
     * @return Collection<int, TaxRule>
     */
    public function activeRulesFor(int $taxGroupId, DateTimeInterface|string $date, ?string $taxType = null): Collection
    {
        $day = Carbon::parse($date)->toDateString();
        $key = $this->cacheKey($taxGroupId, $day, $taxType);

        /** @var Collection<int, TaxRule> $rules */
        $rules = Cache::remember($key, self::TTL_SECONDS, fn (): Collection => TaxRule::query()
            ->active()
            // Grup induk nonaktif menghentikan seluruh aturan anaknya, termasuk yang masih cache lama.
            ->whereHas('taxGroup', fn (Builder $query): Builder => $query->where('is_active', true))
            ->effectiveOn($day)
            ->where('tax_group_id', $taxGroupId)
            ->when($taxType !== null, fn ($query) => $query->where('tax_type', $taxType))
            ->orderBy('tax_type')
            ->orderBy('id')
            ->get());

        return $rules;
    }

    /**
     * Naikkan versi cache secara atomik. Dipanggil saat TaxGroup/TaxRule berubah atau disetujui U6.
     */
    public function invalidateCache(): void
    {
        // increment() adalah satu INCRBY atomik di Valkey/Redis. Hanya pada cold key (atau driver
        // non-Redis yang mengembalikan false) kunci dibuat lebih dulu dengan add() (SET NX).
        if (Cache::increment(self::VERSION_KEY) !== false) {
            return;
        }

        if (! Cache::add(self::VERSION_KEY, 1, now()->addYears(10))) {
            Cache::increment(self::VERSION_KEY);
        }
    }

    private function cacheKey(int $taxGroupId, string $day, ?string $taxType): string
    {
        $version = (int) Cache::get(self::VERSION_KEY, 0);

        return sprintf(
            'tax_rules:v%d:group:%d:type:%s:date:%s',
            $version,
            $taxGroupId,
            $taxType ?? '*',
            $day,
        );
    }
}
