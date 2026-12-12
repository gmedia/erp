<?php

namespace App\Http\Controllers\Portal\Concerns;

use App\Http\Middleware\EnsureExternalPortalContext;
use App\Models\PortalAccount;
use Illuminate\Http\Request;

/**
 * Mengambil akun portal dari atribut request yang diisi {@see EnsureExternalPortalContext}.
 * Tidak pernah membaca identitas dari input klien.
 */
trait InteractsWithPortalAccount
{
    protected function portalAccount(Request $request): PortalAccount
    {
        $account = $request->attributes->get(EnsureExternalPortalContext::ATTRIBUTE);

        if (! $account instanceof PortalAccount) {
            abort(403, 'Portal account context is missing.');
        }

        return $account;
    }
}
