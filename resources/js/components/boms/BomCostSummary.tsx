'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Card, CardContent } from '@/components/ui/card';
import type { BomExplodeResult } from '@/types/manufacturing-bom';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

function CostRow({
    k,
    fallback,
    value,
    strong = false,
}: Readonly<{ k: string; fallback: string; value: string; strong?: boolean }>) {
    return (
        <div className="flex items-baseline justify-between gap-3">
            <dt
                className={
                    strong ? 'font-semibold' : 'text-sm text-muted-foreground'
                }
            >
                <LabelText label={{ key: k, fallback }} />
            </dt>
            <dd
                className={
                    strong
                        ? 'text-lg font-semibold tabular-nums'
                        : 'font-medium tabular-nums'
                }
            >
                {formatCurrencyByRegionalSettings(value)}
            </dd>
        </div>
    );
}

/** Ringkasan roll-up biaya: material, overhead terapan (skala target/batch), dan total. */
export function BomCostSummary({
    result,
}: Readonly<{ result: BomExplodeResult }>) {
    return (
        <Card data-testid="bom-cost-summary" className="py-3">
            <CardContent className="space-y-2 px-4">
                <p className="text-xs text-muted-foreground">
                    <LabelText
                        label={{
                            key: 'page.boms.explode.overhead_basis',
                            fallback:
                                'Overhead is scaled by target quantity ÷ batch size.',
                        }}
                    />{' '}
                    (
                    {formatNumberByRegionalSettings(result.quantity, {
                        maximumFractionDigits: 4,
                    })}{' '}
                    ÷{' '}
                    {formatNumberByRegionalSettings(
                        result.bom.standard_batch_size,
                        {
                            maximumFractionDigits: 4,
                        },
                    )}
                    )
                </p>
                <dl className="space-y-1.5">
                    <CostRow
                        k="page.boms.explode.total_material"
                        fallback="Total Material Cost"
                        value={result.total_material_cost}
                    />
                    <CostRow
                        k="page.boms.explode.applied_overhead"
                        fallback="Applied Overhead Cost"
                        value={result.overhead_cost}
                    />
                    <div className="border-t pt-1.5">
                        <CostRow
                            k="page.boms.explode.grand_total"
                            fallback="Grand Total Cost"
                            value={result.total_cost}
                            strong
                        />
                    </div>
                </dl>
            </CardContent>
        </Card>
    );
}
