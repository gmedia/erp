<?php

namespace App\Actions\RecurringDocuments;

use App\Models\RecurringDocument;
use App\Support\Accounting\BcMath;

class SyncRecurringDocumentLinesAction
{
    /**
     * Ganti seluruh baris template dengan urutan `line_order` baru.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function execute(RecurringDocument $document, array $lines): void
    {
        $document->lines()->delete();

        $order = 1;

        foreach ($lines as $line) {
            $document->lines()->create([
                'line_order' => $order++,
                'product_id' => $this->nullableId($line['product_id'] ?? null),
                'account_id' => $this->nullableId($line['account_id'] ?? null),
                'unit_id' => $this->nullableId($line['unit_id'] ?? null),
                'description' => trim((string) ($line['description'] ?? '')),
                'quantity' => $this->decimal($line['quantity'] ?? 1),
                'unit_price' => $this->decimal($line['unit_price'] ?? 0),
                'discount_percent' => $this->decimal($line['discount_percent'] ?? 0),
                'tax_rule_id' => $this->nullableId($line['tax_rule_id'] ?? null),
                'tax_percent' => $this->decimal($line['tax_percent'] ?? 0),
                'notes' => isset($line['notes']) && trim((string) $line['notes']) !== ''
                    ? trim((string) $line['notes'])
                    : null,
            ]);
        }
    }

    private function nullableId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    private function decimal(mixed $value): string
    {
        return BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', 2);
    }
}
