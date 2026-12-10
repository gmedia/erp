<?php

namespace App\Http\Requests\Pos\V1\Concerns;

use App\Exceptions\ApiErrorException;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosTerminal;

/**
 * Cek cakupan perusahaan/cabang SEBELUM validasi FormRequest (zero-rework guard): ULID pesanan atau
 * pembayaran milik tenant lain dijawab 404 uniform, bukan 422/403 yang membocorkan keberadaan data.
 */
trait AssertsPosRouteScope
{
    private function assertPosOrderInScope(): void
    {
        $terminal = $this->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $ulid = $this->route('posOrder');

        if (! $terminal instanceof PosTerminal || ! is_string($ulid)) {
            return;
        }

        $exists = PosOrder::query()
            ->where('ulid', $ulid)
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id)
            ->exists();

        if (! $exists) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }
    }

    private function assertPosPaymentInScope(): void
    {
        $terminal = $this->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $ulid = $this->route('posPayment');

        if (! $terminal instanceof PosTerminal || ! is_string($ulid)) {
            return;
        }

        $exists = PosPayment::query()
            ->where('ulid', $ulid)
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id)
            ->exists();

        if (! $exists) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }
    }
}
