<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Branch;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Services\DataMigration\MigrationPresetRegistry;

/**
 * Tagihan pemasok terbuka (`open_ap_bills`) — T7A-PR4, #1600.
 *
 * Tagihan dibuat `is_opening_balance = true` (juga pada barisnya, `match_status = not_required` karena tidak
 * ikut 3-way match), status `confirmed` (atau `overdue`), kurs historis, tanpa `TaxDocumentLine`, lalu jurnal
 * `Dr 39900 / Cr AP 21100` bernilai dasar di cabang baris.
 */
final class OpenApBillCommitter extends AbstractOpenDocumentCommitter
{
    protected function commitDocument(
        MigrationBatch $batch,
        MigrationStagingRow $row,
        array $payload,
        Branch $branch,
        array $figures,
        CutoverCommitContext $context,
    ): void {
        $number = $this->requiredString($payload, 'bill_number', $row);
        $billDate = $this->requiredDate($payload, 'bill_date', $row);
        $dueDate = $this->requiredDate($payload, 'due_date', $row);
        $supplier = $this->partners->supplier(
            $batch,
            $context,
            $this->requiredString($payload, 'supplier_code', $row),
            $this->stringValue($payload['supplier_name'] ?? null),
            (int) $branch->id,
        );

        $bill = SupplierBill::query()->create([
            'company_id' => $context->companyId,
            'bill_number' => $number,
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $context->fiscalYearId(),
            'supplier_invoice_number' => $number,
            'supplier_invoice_date' => $billDate,
            'bill_date' => $billDate,
            'due_date' => $dueDate,
            ...$this->monetaryColumns($figures),
            'amount_paid' => '0.00',
            'status' => $this->openDocumentStatus($dueDate, 'confirmed'),
            'is_opening_balance' => true,
            'notes' => $this->documentNotes($batch, $payload),
            'created_by' => $context->userId,
            'confirmed_by' => $context->userId,
            'confirmed_at' => now(),
        ]);

        $memo = __('data_migration.dry_run.ap_line_memo', ['document' => $number]);

        SupplierBillItem::query()->create([
            'supplier_bill_id' => $bill->id,
            'purchase_order_item_id' => null,
            'account_id' => $context->clearing()->id,
            'description' => $memo,
            'quantity' => '1.00',
            'unit_price' => $figures['amount'],
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => $figures['amount'],
            'is_opening_balance' => true,
            'match_status' => SupplierBillItem::MATCH_STATUS_NOT_REQUIRED,
        ]);

        $journal = $this->journals->post(
            $batch,
            $context,
            (int) $branch->id,
            $this->documentReference($batch, $row),
            __('data_migration.commit.journal_description', ['type' => MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS]),
            [
                [
                    'account_id' => (int) $context->clearing()->id,
                    'debit' => $figures['base'],
                    'credit' => '0.00',
                    'memo' => $memo,
                ],
                [
                    'account_id' => (int) $context->role(CutoverAccountResolver::ROLE_AP)->id,
                    'debit' => '0.00',
                    'credit' => $figures['base'],
                    'memo' => $memo,
                ],
            ],
            $bill,
            ['entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS, 'document_number' => $number],
        );

        $bill->forceFill(['journal_entry_id' => $journal->id])->save();

        $this->recorder->record($batch, $bill, $context->userId, metadata: [
            'entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
            'document_number' => $number,
            'row_number' => (int) $row->row_number,
            'journal_entry_id' => (int) $journal->id,
        ]);
    }
}
