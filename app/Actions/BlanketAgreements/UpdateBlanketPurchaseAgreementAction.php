<?php

namespace App\Actions\BlanketAgreements;

use App\Exceptions\ApiErrorException;
use App\Models\BlanketPurchaseAgreement;
use App\Models\BlanketPurchaseAgreementItem;
use App\Support\Accounting\BcMath;
use App\Support\Database\TransactionRetrier;

class UpdateBlanketPurchaseAgreementAction
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function execute(BlanketPurchaseAgreement $agreement, array $attributes, ?int $userId): BlanketPurchaseAgreement
    {
        return TransactionRetrier::run(function () use ($agreement, $attributes, $userId): BlanketPurchaseAgreement {
            $locked = BlanketPurchaseAgreement::query()->whereKey($agreement->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== BlanketPurchaseAgreement::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'blanket_agreement.not_draft', 'blanket_agreement.not_draft');
            }

            $itemsProvided = array_key_exists('items', $attributes);
            $items = is_array($attributes['items'] ?? null) ? $attributes['items'] : [];
            unset($attributes['items']);

            $payload = [];

            foreach (['branch_id', 'supplier_id', 'currency_code', 'start_date', 'end_date', 'terms', 'notes'] as $key) {
                if (array_key_exists($key, $attributes)) {
                    $payload[$key] = $attributes[$key];
                }
            }

            if (array_key_exists('title', $attributes)) {
                $payload['title'] = trim((string) $attributes['title']);
            }

            if (array_key_exists('number', $attributes)) {
                $number = trim((string) ($attributes['number'] ?? ''));
                if ($number !== '') {
                    $payload['number'] = $number;
                }
            }

            if (array_key_exists('max_amount', $attributes)) {
                $payload['max_amount'] = $attributes['max_amount'] !== null
                    ? $this->decimal($attributes['max_amount'])
                    : null;
            }

            if (array_key_exists('currency_code', $payload) && $payload['currency_code'] === null) {
                $payload['currency_code'] = 'IDR';
            }

            if (array_key_exists('branch_id', $payload) && $payload['branch_id'] === null) {
                $payload['branch_id'] = null;
            }

            $payload['updated_by'] = $userId;
            $locked->update($payload);

            if ($itemsProvided) {
                $locked->items()->delete();

                foreach ($items as $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    BlanketPurchaseAgreementItem::query()->create([
                        'blanket_purchase_agreement_id' => $locked->id,
                        'product_id' => (int) $item['product_id'],
                        'unit_id' => (int) $item['unit_id'],
                        'description' => trim((string) $item['description']),
                        'agreed_unit_price' => $this->decimal($item['agreed_unit_price']),
                        'contracted_qty' => $this->decimal($item['contracted_qty']),
                        'released_qty' => '0.0000',
                        'notes' => $item['notes'] ?? null,
                    ]);
                }
            }

            return $locked;
        }, 'concurrency.conflict');
    }

    private function decimal(mixed $value): string
    {
        return BcMath::round(BcMath::normalizeDecimalString($value) ?? '0', 4);
    }
}
