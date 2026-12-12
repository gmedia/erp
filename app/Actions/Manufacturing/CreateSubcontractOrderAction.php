<?php

namespace App\Actions\Manufacturing;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Manufacturing\Concerns\SyncsSubcontractOrderItems;
use App\Models\SubcontractOrder;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Buat pesanan subkontrak draft (T6B-PR5, #1343).
 *
 * Header dan item ditulis dalam satu transaksi. Baris item diurutkan berdasarkan `product_id` agar
 * penguncian deterministik dan tidak deadlock antar permintaan.
 */
class CreateSubcontractOrderAction
{
    use SyncsSubcontractOrderItems;

    public function __construct(private readonly GenerateDefaultDocumentNumberAction $numbers) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(array $data, int $branchId, int $companyId): SubcontractOrder
    {
        return TransactionRetrier::run(function () use ($data, $branchId, $companyId): SubcontractOrder {
            $order = SubcontractOrder::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'supplier_id' => (int) $data['supplier_id'],
                'bill_of_material_id' => isset($data['bill_of_material_id']) ? (int) $data['bill_of_material_id'] : null,
                'production_order_id' => isset($data['production_order_id']) ? (int) $data['production_order_id'] : null,
                'order_number' => $this->resolveOrderNumber($data, $branchId, $companyId),
                'status' => SubcontractOrder::STATUS_DRAFT,
                'due_date' => $data['due_date'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->replaceItems($order, $this->normalizeItems($data['items'] ?? []));

            return $order->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveOrderNumber(array $data, int $branchId, int $companyId): string
    {
        $number = isset($data['order_number']) && is_string($data['order_number']) ? trim($data['order_number']) : '';

        if ($number !== '') {
            return $number;
        }

        return $this->numbers->execute(
            documentType: SubcontractOrder::DOCUMENT_TYPE,
            prefix: SubcontractOrder::DOCUMENT_PREFIX,
            branchId: $branchId,
            date: Carbon::now(),
            companyId: $companyId,
            existingModel: SubcontractOrder::class,
            numberColumn: 'order_number',
        );
    }
}
