<?php

declare(strict_types=1);

namespace App\Services\Bpa;

use Closure;

/**
 * Konteks eksekusi BPA per request/job (T8B-BPA2, #1641).
 *
 * Menyimpan `hopDepth` berjalan agar model yang disentuh di dalam aksi BPA
 * memancarkan ErpDomainEvent dengan `hopDepth = parent + 1` dan tidak memicu
 * evaluasi BPA berulang. Instance di-bind `scoped` (dibuang per request/job
 * Octane) dan `runAtDepth()` selalu memulihkan nilai sebelumnya lewat `finally`.
 */
final class BpaExecutionContext
{
    private int $hopDepth = 0;

    public function currentDepth(): int
    {
        return $this->hopDepth;
    }

    public function depth(): int
    {
        return $this->hopDepth;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAtDepth(int $depth, Closure $callback): mixed
    {
        $previous = $this->hopDepth;
        $this->hopDepth = max(0, $depth);

        try {
            return $callback();
        } finally {
            $this->hopDepth = $previous;
        }
    }

    public function reset(): void
    {
        $this->hopDepth = 0;
    }
}
