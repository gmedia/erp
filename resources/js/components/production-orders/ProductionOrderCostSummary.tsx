'use client';

import { LabelText } from '@/components/common/TranslatedText';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { Link } from 'react-router-dom';
import { journalSearchPath } from './production-order-helpers';

const money = (value: string) =>
    formatCurrencyByRegionalSettings(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });

function CostRow({
    labelKey,
    fallback,
    value,
    strong = false,
    testId,
}: Readonly<{
    labelKey: string;
    fallback: string;
    value: string;
    strong?: boolean;
    testId: string;
}>) {
    return (
        <div
            className={`flex items-center justify-between gap-3 ${strong ? 'border-t pt-2 font-semibold' : ''}`}
        >
            <dt className="text-muted-foreground">
                <LabelText label={{ key: labelKey, fallback }} />
            </dt>
            <dd className="tabular-nums" data-testid={testId}>
                {money(value)}
            </dd>
        </div>
    );
}

function JournalLink({
    labelKey,
    fallback,
    journal,
    testId,
}: Readonly<{
    labelKey: string;
    fallback: string;
    journal: ProductionOrderItem['wip_journal'];
    testId: string;
}>) {
    return (
        <div className="flex items-center justify-between gap-3">
            <dt className="text-muted-foreground">
                <LabelText label={{ key: labelKey, fallback }} />
            </dt>
            <dd>
                {journal ? (
                    <Link
                        to={journalSearchPath(journal.entry_number)}
                        className="text-primary underline"
                        data-testid={testId}
                    >
                        {journal.entry_number}
                    </Link>
                ) : (
                    '-'
                )}
            </dd>
        </div>
    );
}

/** Rincian biaya aktual (material, overhead, selisih, total) dan tautan jurnal WIP / penyelesaian. */
export function ProductionOrderCostSummary({
    order,
}: Readonly<{ order: ProductionOrderItem }>) {
    return (
        <section
            className="space-y-2 rounded-md border p-3 text-sm"
            data-testid="production-order-cost-summary"
        >
            <h3 className="text-sm font-semibold">
                <LabelText
                    label={{
                        key: 'page.production_orders.cost.title',
                        fallback: 'Cost & Variance',
                    }}
                />
            </h3>
            <dl className="space-y-2">
                <CostRow
                    labelKey="page.production_orders.cost.material"
                    fallback="Material Cost"
                    value={order.material_cost}
                    testId="cost-material"
                />
                <CostRow
                    labelKey="page.production_orders.cost.overhead"
                    fallback="Overhead Cost"
                    value={order.overhead_cost}
                    testId="cost-overhead"
                />
                <CostRow
                    labelKey="page.production_orders.cost.variance"
                    fallback="Variance"
                    value={order.variance_cost}
                    testId="cost-variance"
                />
                <CostRow
                    labelKey="page.production_orders.cost.total"
                    fallback="Total Cost"
                    value={order.total_cost}
                    testId="cost-total"
                    strong
                />
                <JournalLink
                    labelKey="page.production_orders.cost.wip_journal"
                    fallback="WIP Journal"
                    journal={order.wip_journal}
                    testId="wip-journal-link"
                />
                <JournalLink
                    labelKey="page.production_orders.cost.completion_journal"
                    fallback="Completion Journal"
                    journal={order.completion_journal}
                    testId="completion-journal-link"
                />
            </dl>
        </section>
    );
}
