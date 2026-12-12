<?php

namespace App\Actions\Manufacturing;

use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrder;
use App\Services\Manufacturing\SubcontractComponentScopeValidator;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Keluarkan komponen/material ke subkontraktor (T6B-PR5, #1343): issued|in_progress -> in_progress.
 *
 * Satu transaksi atomik dengan kunci baris order: cakupan komponen divalidasi ulang di bawah kunci,
 * setiap baris `subcontract_component_issues` dibuat, lalu `StockPostingService` memposting movement
 * keluar `subcontract_issue` beserta pemeriksaan saldo (422 bila stok kurang). Kegagalan di langkah
 * mana pun membatalkan seluruh pengeluaran.
 */
class IssueSubcontractComponentsAction
{
    public function __construct(
        private readonly StockPostingService $stock,
        private readonly SubcontractOrderGuard $guard,
        private readonly SubcontractComponentScopeValidator $validator,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $components
     */
    public function execute(SubcontractOrder $order, string $issuedAt, array $components): SubcontractOrder
    {
        return TransactionRetrier::run(function () use ($order, $issuedAt, $components): SubcontractOrder {
            /** @var SubcontractOrder $locked */
            $locked = SubcontractOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->guard->assertIssuable($locked);

            $normalized = $this->validator->validate($locked, $components);
            $issuedAtValue = Carbon::parse($issuedAt);
            $issues = [];

            foreach ($normalized as $component) {
                $issues[] = SubcontractComponentIssue::query()->create([
                    'company_id' => $locked->company_id,
                    'subcontract_order_id' => $locked->id,
                    'product_id' => $component['product_id'],
                    'product_lot_id' => $component['product_lot_id'],
                    'warehouse_id' => $component['warehouse_id'],
                    'warehouse_bin_id' => $component['warehouse_bin_id'],
                    'quantity' => $component['quantity'],
                    'unit_cost' => $component['unit_cost'],
                    'issued_at' => $issuedAtValue,
                    'notes' => $component['notes'],
                ]);
            }

            $movements = $this->stock->postSubcontractComponentIssue($locked, $issuedAt, array_map(
                static fn (SubcontractComponentIssue $issue, array $component): array => [
                    ...$component,
                    'issue_id' => $issue->id,
                ],
                $issues,
                $normalized,
            ));

            foreach ($issues as $index => $issue) {
                $issue->forceFill(['stock_movement_id' => $movements[$index]->id])->save();
            }

            $locked->forceFill(['status' => SubcontractOrder::STATUS_IN_PROGRESS])->save();

            return $locked->refresh();
        }, 'concurrency.conflict');
    }
}
