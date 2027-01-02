<?php

namespace App\Actions\RecurringDocuments;

use App\Exceptions\ApiErrorException;
use App\Models\RecurringDocument;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

class UpdateRecurringDocumentAction
{
    public function __construct(
        private readonly SyncRecurringDocumentLinesAction $syncLines,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(RecurringDocument $document, array $attributes, ?int $userId): RecurringDocument
    {
        return TransactionRetrier::run(function () use ($document, $attributes, $userId): RecurringDocument {
            /** @var RecurringDocument $locked */
            $locked = RecurringDocument::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [RecurringDocument::STATUS_COMPLETED, RecurringDocument::STATUS_CANCELLED], true)) {
                throw ApiErrorException::translated(
                    422,
                    'recurring_document.not_editable',
                    'recurring_document.not_editable',
                );
            }

            $linesProvided = array_key_exists('lines', $attributes);
            $lines = is_array($attributes['lines'] ?? null) ? $attributes['lines'] : [];
            unset($attributes['lines']);

            $payload = [];

            foreach ([
                'branch_id', 'document_type', 'name', 'customer_id', 'supplier_id',
                'currency', 'exchange_rate', 'payment_term_days', 'frequency',
                'interval_count', 'start_date', 'end_date', 'next_run_date',
                'max_occurrences', 'generation_mode', 'notes',
            ] as $key) {
                if (array_key_exists($key, $attributes)) {
                    $payload[$key] = $attributes[$key];
                }
            }

            if (array_key_exists('code', $attributes)) {
                $code = trim((string) ($attributes['code'] ?? ''));

                if ($code !== '') {
                    $payload['code'] = $code;
                }
            }

            if (array_key_exists('name', $payload)) {
                $payload['name'] = trim((string) $payload['name']);
            }

            if (array_key_exists('currency', $payload)) {
                $payload['currency'] = strtoupper((string) ($payload['currency'] ?? 'IDR'));
            }

            if (array_key_exists('exchange_rate', $payload)) {
                $payload['exchange_rate'] = $payload['exchange_rate'] !== null && $payload['exchange_rate'] !== ''
                    ? BcMath::round(BcMath::normalizeDecimalString($payload['exchange_rate']) ?? '0', 6)
                    : null;
            }

            if (array_key_exists('payment_term_days', $payload)) {
                $payload['payment_term_days'] = $payload['payment_term_days'] !== null && $payload['payment_term_days'] !== ''
                    ? (int) $payload['payment_term_days']
                    : 30;
            }

            if (array_key_exists('interval_count', $payload)) {
                $payload['interval_count'] = $payload['interval_count'] !== null && $payload['interval_count'] !== ''
                    ? (int) $payload['interval_count']
                    : 1;
            }

            if (array_key_exists('max_occurrences', $payload)) {
                $payload['max_occurrences'] = $payload['max_occurrences'] !== null && $payload['max_occurrences'] !== ''
                    ? (int) $payload['max_occurrences']
                    : null;
            }

            $typeChanged = array_key_exists('document_type', $payload)
                && $payload['document_type'] !== $locked->document_type;

            if ($typeChanged && $payload['document_type'] === RecurringDocument::TYPE_SUPPLIER_BILL) {
                $payload['customer_id'] = null;
            }

            if ($typeChanged && $payload['document_type'] === RecurringDocument::TYPE_CUSTOMER_INVOICE) {
                $payload['supplier_id'] = null;
            }

            $payload['updated_by'] = $userId;
            $locked->update($payload);

            if ($linesProvided) {
                $this->syncLines->execute($locked, $lines);
            }

            return $locked;
        }, 'concurrency.conflict');
    }
}
