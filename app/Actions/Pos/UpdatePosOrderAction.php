<?php

namespace App\Actions\Pos;

use App\Actions\Pos\Concerns\CalculatesPosOrderLines;
use App\Actions\Pos\Concerns\WritesPosOrderItems;
use App\Exceptions\ApiErrorException;
use App\Models\PosOrder;
use App\Models\PosTerminal;
use Illuminate\Support\Facades\DB;

/**
 * Pembaruan baris open bill POS native (T6C-POS-PR7, #1256).
 *
 * Hanya pesanan berstatus `open_bill` tanpa pembayaran yang boleh diubah. Total, DPP, pajak, dan
 * pembulatan dihitung ulang BCMath dari baris baru; belum ada stok maupun jurnal yang terlanjur
 * diposting sehingga penggantian baris aman.
 */
class UpdatePosOrderAction
{
    use CalculatesPosOrderLines, WritesPosOrderItems;

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, PosOrder $order, array $data): PosOrder
    {
        return DB::transaction(function () use ($terminal, $order, $data): PosOrder {
            $locked = PosOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PosOrder::STATUS_OPEN_BILL || $locked->payments()->exists()) {
                throw ApiErrorException::translated(409, 'pos.order_not_open_bill', 'pos.order_not_open_bill');
            }

            $totals = $this->calculatePosOrderLines(
                array_values($data['items']),
                $data['discount_amount'] ?? '0',
                $locked->transacted_at,
                (int) $terminal->company_id,
                (int) $terminal->rounding_step,
            );

            $locked->forceFill([
                'customer_id' => array_key_exists('customer_id', $data)
                    ? $this->resolvePosCustomerId($terminal, $data['customer_id'])
                    : $locked->customer_id,
                'tax_treatment' => array_key_exists('tax_treatment', $data) && $data['tax_treatment'] !== null
                    ? (string) $data['tax_treatment']
                    : $locked->tax_treatment,
                'counterparty_name' => array_key_exists('counterparty_name', $data) ? $data['counterparty_name'] : $locked->counterparty_name,
                'counterparty_npwp_16' => array_key_exists('counterparty_npwp_16', $data) ? $data['counterparty_npwp_16'] : $locked->counterparty_npwp_16,
                'counterparty_nik' => array_key_exists('counterparty_nik', $data) ? $data['counterparty_nik'] : $locked->counterparty_nik,
                'counterparty_nitku_22' => array_key_exists('counterparty_nitku_22', $data) ? $data['counterparty_nitku_22'] : $locked->counterparty_nitku_22,
                'counterparty_address' => array_key_exists('counterparty_address', $data) ? $data['counterparty_address'] : $locked->counterparty_address,
                'subtotal' => $totals['subtotal'],
                'discount_amount' => $totals['discount_amount'],
                'dpp_amount' => $totals['dpp_amount'],
                'tax_amount' => $totals['tax_amount'],
                'rounding_amount' => $totals['rounding_amount'],
                'grand_total' => $totals['grand_total'],
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ])->save();

            $this->replacePosOrderItems($locked, $totals['lines']);

            return $locked->refresh()->load($this->posOrderRelations());
        });
    }
}
