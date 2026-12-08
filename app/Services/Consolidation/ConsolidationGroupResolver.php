<?php

namespace App\Services\Consolidation;

use App\Models\Company;

/**
 * Menelusuri hierarki grup dari perusahaan induk (T4D-PR5, #1098).
 *
 * Hanya anak AKTIF yang ditelusuri, dengan set `visited` agar data melingkar tidak membuat loop.
 * Hanya entitas berpengendalian penuh (`full`) yang diteruskan ke anak-anaknya. Kepemilikan efektif
 * antar tingkat = kepemilikan efektif induk x persentase anak / 100 (mis. 80% x 80% = 64%).
 */
class ConsolidationGroupResolver
{
    /**
     * @return list<array{company: Company, effective_ownership: string, method: string}>
     */
    public function resolve(Company $parent): array
    {
        $entries = [[
            'company' => $parent,
            'effective_ownership' => '100.0000',
            'method' => Company::CONSOLIDATION_FULL,
        ]];

        $visited = [$parent->id => true];
        $queue = [$entries[0]];

        while ($queue !== []) {
            $current = array_shift($queue);

            $children = Company::query()
                ->where('parent_company_id', $current['company']->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->with('baseCurrency')
                ->get();

            foreach ($children as $child) {
                if (isset($visited[$child->id])) {
                    continue;
                }

                $visited[$child->id] = true;

                $entry = [
                    'company' => $child,
                    'effective_ownership' => ConsolidationMath::round(bcdiv(bcmul($current['effective_ownership'], (string) $child->ownership_percentage, 8), '100', 8), 4),
                    'method' => (string) $child->consolidation_method,
                ];
                $entries[] = $entry;

                if ($entry['method'] === Company::CONSOLIDATION_FULL) {
                    $queue[] = $entry;
                }
            }
        }

        return $entries;
    }
}
