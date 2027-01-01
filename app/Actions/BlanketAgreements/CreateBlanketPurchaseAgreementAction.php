<?php

namespace App\Actions\BlanketAgreements;

use App\Models\BlanketPurchaseAgreement;
use App\Models\BlanketPurchaseAgreementItem;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

class CreateBlanketPurchaseAgreementAction
{
    /**
     * @param  array<string, mixed>  $attributes  sudah divalidasi, termasuk `company_id`
     */
    public function execute(array $attributes, int $companyId, ?int $userId): BlanketPurchaseAgreement
    {
        return TransactionRetrier::run(function () use ($attributes, $companyId, $userId): BlanketPurchaseAgreement {
            $items = is_array($attributes['items'] ?? null) ? $attributes['items'] : [];

            $number = trim((string) ($attributes['number'] ?? ''));
            if ($number === '') {
                $number = $this->nextNumber($companyId);
            }

            $agreement = BlanketPurchaseAgreement::query()->create([
                'company_id' => $companyId,
                'branch_id' => $attributes['branch_id'] ?? null,
                'supplier_id' => (int) $attributes['supplier_id'],
                'number' => $number,
                'title' => trim((string) $attributes['title']),
                'currency_code' => $attributes['currency_code'] ?? 'IDR',
                'start_date' => $attributes['start_date'],
                'end_date' => $attributes['end_date'],
                'max_amount' => ($attributes['max_amount'] ?? null) !== null
                    ? $this->decimal($attributes['max_amount'])
                    : null,
                'committed_amount' => '0.0000',
                'status' => BlanketPurchaseAgreement::STATUS_DRAFT,
                'terms' => $attributes['terms'] ?? null,
                'notes' => $attributes['notes'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $this->createItem($agreement, $item);
            }

            return $agreement;
        }, 'concurrency.conflict');
    }

    /**
     * Nomor otomatis `BPA-YYYY-NNNN` per perusahaan (tidak bentrok dengan prefix modul BPA Rules).
     */
    private function nextNumber(int $companyId): string
    {
        $prefix = 'BPA-' . now()->format('Y') . '-';
        $last = BlanketPurchaseAgreement::withTrashed()
            ->where('company_id', $companyId)
            ->where('number', 'like', $prefix . '%')
            ->pluck('number')
            ->map(fn ($number): int => (int) substr((string) $number, strlen($prefix)))
            ->max() ?? 0;

        return $prefix . str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function createItem(BlanketPurchaseAgreement $agreement, array $item): void
    {
        BlanketPurchaseAgreementItem::query()->create([
            'blanket_purchase_agreement_id' => $agreement->id,
            'product_id' => (int) $item['product_id'],
            'unit_id' => (int) $item['unit_id'],
            'description' => trim((string) $item['description']),
            'agreed_unit_price' => $this->decimal($item['agreed_unit_price']),
            'contracted_qty' => $this->decimal($item['contracted_qty']),
            'released_qty' => '0.0000',
            'notes' => $item['notes'] ?? null,
        ]);
    }

    private function decimal(mixed $value): string
    {
        return BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', 4);
    }
}
