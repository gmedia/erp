<?php

namespace App\Actions\Manufacturing;

use App\Actions\Manufacturing\Concerns\SyncsSubcontractOrderItems;
use App\Models\SubcontractOrder;
use App\Support\Database\TransactionRetrier;

/**
 * Ubah pesanan subkontrak draft (T6B-PR5, #1343).
 *
 * Hanya header yang boleh berubah selama `draft`; `items` (bila dikirim) diganti utuh dalam transaksi
 * yang sama. Branch/company/status tidak pernah ditimpa dari payload CRUD (partial-PUT aman).
 */
class UpdateSubcontractOrderAction
{
    use SyncsSubcontractOrderItems;

    public function __construct(private readonly SubcontractOrderGuard $guard) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(SubcontractOrder $order, array $data): SubcontractOrder
    {
        return TransactionRetrier::run(function () use ($order, $data): SubcontractOrder {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertEditable($locked);

            $locked->fill([
                'supplier_id' => isset($data['supplier_id']) ? (int) $data['supplier_id'] : $locked->supplier_id,
                'bill_of_material_id' => array_key_exists('bill_of_material_id', $data)
                    ? ($data['bill_of_material_id'] !== null ? (int) $data['bill_of_material_id'] : null)
                    : $locked->bill_of_material_id,
                'production_order_id' => array_key_exists('production_order_id', $data)
                    ? ($data['production_order_id'] !== null ? (int) $data['production_order_id'] : null)
                    : $locked->production_order_id,
                'order_number' => isset($data['order_number']) ? (string) $data['order_number'] : $locked->order_number,
                'due_date' => array_key_exists('due_date', $data) ? $data['due_date'] : $locked->due_date?->toDateString(),
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ]);

            $locked->save();

            if (isset($data['items']) && is_array($data['items'])) {
                $this->replaceItems($locked, $this->normalizeItems($data['items']));
            }

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}
