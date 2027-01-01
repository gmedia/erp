<?php

namespace App\Actions\SalesPromotions;

use App\Models\SalesPromotion;
use App\Models\SalesPromotionTarget;
use Illuminate\Support\Facades\DB;

/**
 * Simpan promosi beserta target kategori/produk secara atomik (#2302).
 */
class SaveSalesPromotionAction
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, mixed>  $targets
     */
    public function create(array $attributes, array $targets): SalesPromotion
    {
        return DB::transaction(function () use ($attributes, $targets): SalesPromotion {
            $promotion = SalesPromotion::query()->create($attributes);
            $this->syncTargets($promotion, $targets);

            return $promotion->load(['branch', 'targets', 'coupons']);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, mixed>|null  $targets  null = pertahankan target lama
     */
    public function update(SalesPromotion $promotion, array $attributes, ?array $targets): SalesPromotion
    {
        return DB::transaction(function () use ($promotion, $attributes, $targets): SalesPromotion {
            $promotion->fill($attributes);
            $promotion->save();

            if ($targets !== null) {
                $this->syncTargets($promotion, $targets);
            }

            return $promotion->refresh()->load(['branch', 'targets', 'coupons']);
        });
    }

    /**
     * @param  array<int, mixed>  $targets
     */
    private function syncTargets(SalesPromotion $promotion, array $targets): void
    {
        $rows = [];

        foreach ($targets as $target) {
            if (! is_array($target)) {
                continue;
            }

            $type = (string) ($target['target_type'] ?? '');
            $targetId = (int) ($target['target_id'] ?? 0);

            if (! in_array($type, SalesPromotionTarget::TYPES, true) || $targetId <= 0) {
                continue;
            }

            $rows["{$type}:{$targetId}"] = [
                'target_type' => $type,
                'target_id' => $targetId,
            ];
        }

        SalesPromotionTarget::query()
            ->where('sales_promotion_id', $promotion->id)
            ->delete();

        if ($rows !== []) {
            $promotion->targets()->createMany(array_values($rows));
        }
    }
}
