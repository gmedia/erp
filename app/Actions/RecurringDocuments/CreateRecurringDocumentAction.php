<?php

namespace App\Actions\RecurringDocuments;

use App\Models\RecurringDocument;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

class CreateRecurringDocumentAction
{
    public function __construct(
        private readonly SyncRecurringDocumentLinesAction $syncLines,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  sudah divalidasi, termasuk `company_id`
     */
    public function execute(array $attributes, int $companyId, ?int $userId): RecurringDocument
    {
        return TransactionRetrier::run(function () use ($attributes, $companyId, $userId): RecurringDocument {
            $lines = is_array($attributes['lines'] ?? null) ? $attributes['lines'] : [];
            $documentType = (string) $attributes['document_type'];
            $code = trim((string) ($attributes['code'] ?? ''));

            if ($code === '') {
                $code = $this->nextCode($companyId, $documentType);
            }

            $document = RecurringDocument::query()->create([
                'company_id' => $companyId,
                'branch_id' => (int) $attributes['branch_id'],
                'document_type' => $documentType,
                'code' => $code,
                'name' => trim((string) $attributes['name']),
                'customer_id' => $documentType === RecurringDocument::TYPE_CUSTOMER_INVOICE
                    ? (int) $attributes['customer_id']
                    : null,
                'supplier_id' => $documentType === RecurringDocument::TYPE_SUPPLIER_BILL
                    ? (int) $attributes['supplier_id']
                    : null,
                'currency' => strtoupper((string) ($attributes['currency'] ?? 'IDR')),
                'exchange_rate' => ($attributes['exchange_rate'] ?? null) !== null
                    ? $this->decimal($attributes['exchange_rate'], 6)
                    : null,
                'payment_term_days' => (int) ($attributes['payment_term_days'] ?? 30),
                'frequency' => (string) $attributes['frequency'],
                'interval_count' => (int) ($attributes['interval_count'] ?? 1),
                'start_date' => $attributes['start_date'],
                'end_date' => $attributes['end_date'] ?? null,
                'next_run_date' => $attributes['next_run_date'],
                'last_run_at' => null,
                'max_occurrences' => ($attributes['max_occurrences'] ?? null) !== null
                    ? (int) $attributes['max_occurrences']
                    : null,
                'run_count' => 0,
                'generation_mode' => (string) ($attributes['generation_mode'] ?? RecurringDocument::MODE_DRAFT),
                'status' => RecurringDocument::STATUS_ACTIVE,
                'notes' => $attributes['notes'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->syncLines->execute($document, $lines);

            return $document;
        }, 'concurrency.conflict');
    }

    /**
     * Nomor otomatis per perusahaan: `RCI-YYYY-NNNN` (AR) atau `RCB-YYYY-NNNN` (AP).
     */
    private function nextCode(int $companyId, string $documentType): string
    {
        $prefix = ($documentType === RecurringDocument::TYPE_SUPPLIER_BILL ? 'RCB-' : 'RCI-')
            . now()->format('Y') . '-';

        $last = RecurringDocument::query()
            ->where('company_id', $companyId)
            ->where('code', 'like', $prefix . '%')
            ->pluck('code')
            ->map(fn (mixed $code): int => (int) substr((string) $code, strlen($prefix)))
            ->max() ?? 0;

        return $prefix . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    private function decimal(mixed $value, int $precision): string
    {
        return BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', $precision);
    }
}
