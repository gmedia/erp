<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Services\DataMigration\MigrationPresetRegistry;

/**
 * Faktur penjualan terbuka (`open_ar_invoices`) — T7A-PR4, #1600.
 *
 * Faktur dibuat `is_opening_balance = true`, status `sent` (atau `overdue` bila lewat jatuh tempo), kurs historis,
 * tanpa `TaxDocumentLine`, lalu jurnal `Dr AR 11200 / Cr 39900` bernilai dasar (nominal x kurs) di cabang baris.
 */
final class OpenArInvoiceCommitter extends AbstractOpenDocumentCommitter
{
    protected function commitDocument(
        MigrationBatch $batch,
        MigrationStagingRow $row,
        array $payload,
        Branch $branch,
        array $figures,
        CutoverCommitContext $context,
    ): void {
        $number = $this->requiredString($payload, 'invoice_number', $row);
        $dueDate = $this->requiredDate($payload, 'due_date', $row);
        $customer = $this->partners->customer(
            $batch,
            $context,
            $this->requiredString($payload, 'customer_code', $row),
            $this->stringValue($payload['customer_name'] ?? null),
            (int) $branch->id,
        );

        $invoice = CustomerInvoice::query()->create([
            'company_id' => $context->companyId,
            'invoice_number' => $number,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $context->fiscalYearId(),
            'invoice_date' => $this->requiredDate($payload, 'invoice_date', $row),
            'due_date' => $dueDate,
            ...$this->monetaryColumns($figures),
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'status' => $this->openDocumentStatus($dueDate, 'sent'),
            'is_opening_balance' => true,
            'notes' => $this->documentNotes($batch, $payload),
            'created_by' => $context->userId,
            'sent_by' => $context->userId,
            'sent_at' => now(),
        ]);

        CustomerInvoiceItem::query()->create([
            'customer_invoice_id' => $invoice->id,
            'account_id' => $context->clearing()->id,
            'description' => __('data_migration.dry_run.ar_line_memo', ['document' => $number]),
            'quantity' => '1.00',
            'unit_price' => $figures['amount'],
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => $figures['amount'],
        ]);

        $memo = __('data_migration.dry_run.ar_line_memo', ['document' => $number]);
        $journal = $this->journals->post(
            $batch,
            $context,
            (int) $branch->id,
            $this->documentReference($batch, $row),
            __('data_migration.commit.journal_description', [
                'type' => MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
            ]),
            [
                [
                    'account_id' => (int) $context->role(CutoverAccountResolver::ROLE_AR)->id,
                    'debit' => $figures['base'],
                    'credit' => '0.00',
                    'memo' => $memo,
                ],
                [
                    'account_id' => (int) $context->clearing()->id,
                    'debit' => '0.00',
                    'credit' => $figures['base'],
                    'memo' => $memo,
                ],
            ],
            $invoice,
            ['entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES, 'document_number' => $number],
        );

        $invoice->forceFill(['journal_entry_id' => $journal->id])->save();

        $this->recorder->record($batch, $invoice, $context->userId, metadata: [
            'entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
            'document_number' => $number,
            'row_number' => (int) $row->row_number,
            'journal_entry_id' => (int) $journal->id,
        ]);
    }
}
