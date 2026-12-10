<?php

namespace App\Http\Controllers\Pos\V1\Concerns;

use App\Exceptions\ApiErrorException;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosTerminal;
use Illuminate\Http\Request;

/**
 * Resolusi konteks POS native (T6C-POS-PR7, #1256): terminal selalu dari middleware token, dan
 * pesanan/pembayaran selalu dibatasi perusahaan + cabang terminal. ULID milik tenant lain menjadi
 * 404 uniform agar tidak ada oracle lintas perusahaan/cabang.
 */
trait ResolvesPosResources
{
    private function posTerminal(Request $request): PosTerminal
    {
        $terminal = $request->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);

        if (! $terminal instanceof PosTerminal) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        return $terminal;
    }

    private function posOrder(Request $request, string $ulid): PosOrder
    {
        $terminal = $this->posTerminal($request);

        $order = PosOrder::query()
            ->where('ulid', $ulid)
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id)
            ->first();

        if ($order === null) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }

        return $order;
    }

    private function posPayment(Request $request, string $ulid): PosPayment
    {
        $terminal = $this->posTerminal($request);

        $payment = PosPayment::query()
            ->where('ulid', $ulid)
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id)
            ->first();

        if ($payment === null) {
            throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
        }

        return $payment;
    }
}
