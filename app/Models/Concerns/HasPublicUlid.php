<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Kunci URL publik berbasis ULID (#817/#818).
 *
 * - Kolom publik `ulid` (char 26, unique) menjadi route key API dan SPA.
 * - PK bigint tetap untuk FK, relasi, dan payload.
 * - Transisi: binding menerima id numerik selama fallback aktif
 *   (`config('ulid.numeric_route_fallback')`), dan setiap pemakaian dicatat
 *   sekali per request agar log tidak membanjir.
 * - ULID bukan kontrol akses: otorisasi tetap di permission dan cabang.
 *
 * @mixin Model
 */
trait HasPublicUlid
{
    use HasUlids;

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * @param  Builder<static>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return Builder<static>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $key = (string) $value;

        if ($field !== null && $field !== 'ulid') {
            return $query->where($field, $value);
        }

        if (Str::isUlid($key)) {
            return $query->where('ulid', strtolower($key));
        }

        if (ctype_digit($key) && $this->allowsNumericRouteFallback()) {
            $this->logNumericRouteFallback($key);

            return $query->where($this->getKeyName(), $key);
        }

        // Bukan ULID dan bukan fallback numerik: tidak ada yang cocok.
        return $query->whereRaw('1 = 0');
    }

    /**
     * Fallback id numerik di route binding. Default mengikuti `config('ulid.numeric_route_fallback')`
     * (transisi global). Entitas baru yang tidak punya klien lama (mis. recruitment, #1391) menimpa
     * ini menjadi `false` agar hanya ULID yang diterima sejak awal.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return (bool) config('ulid.numeric_route_fallback', true);
    }

    /**
     * Catat pemakaian id numerik di URL (transisi #817).
     *
     * Dedup per request lewat atribut request (bukan static property), supaya
     * aman di Octane: worker long-running tidak membawa state antar request.
     */
    private function logNumericRouteFallback(string $key): void
    {
        $request = request();
        $seen = $request->attributes->get('ulid_numeric_fallback_logged', []);
        $logKey = static::class . ':' . $key;

        if (in_array($logKey, $seen, true)) {
            return;
        }

        $request->attributes->set('ulid_numeric_fallback_logged', [...$seen, $logKey]);

        Log::channel((string) config('ulid.log_channel', 'stack'))
            ->info('ulid.numeric_route_fallback', [
                'context' => 'route-binding',
                'model' => class_basename(static::class),
                'id' => $key,
                'route' => $request->route()?->uri(),
                'user_id' => auth()->id(),
            ]);
    }
}
