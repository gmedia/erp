<?php

namespace App\Http\Controllers\Hr\Concerns;

use Illuminate\Http\Request;

/**
 * Parser integer positif yang ketat untuk input mentah (body & query) pada modul HR Leave (#1046).
 *
 * Hanya integer positif atau string digit positif tanpa tanda/spasi/desimal yang diterima.
 * Selainnya (bool, float, array, objek) dianggap tidak ada (null), sehingga tidak pernah
 * memicu pencarian lintas cabang maupun coercion PHP yang tidak diinginkan.
 */
trait ParsesStrictPositiveInt
{
    /**
     * Mengembalikan integer positif bila nilai valid, selain itu null.
     */
    protected function scalarPositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/\A[1-9]\d*\z/', $value) !== 1) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return $parsed === false ? null : $parsed;
    }

    /**
     * Filter integer positif dari query string; array, desimal, atau nol dianggap tidak ada.
     */
    protected function intQuery(Request $request, string $key): ?int
    {
        return $this->scalarPositiveInt($request->query($key));
    }
}
