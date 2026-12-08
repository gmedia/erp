'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import type { MrpRunItem, MrpRunLineItem } from '@/types/manufacturing-mrp';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { Boxes, Factory, FileText, ShoppingCart } from 'lucide-react';
import { actionKind } from './mrp-helpers';

interface MrpSummaryCardsProps {
    run: MrpRunItem | null;
    lines: MrpRunLineItem[];
}

/** KPI run terpilih: item dianalisis, kekurangan, rekomendasi beli, dan rekomendasi produksi. */
export function MrpSummaryCards({
    run,
    lines,
}: Readonly<MrpSummaryCardsProps>) {
    const { t } = useTranslation();
    const count = (value: number) => formatNumberByRegionalSettings(value);
    const shortageLines = lines.filter(
        (line) => line.recommended_action !== 'none',
    );
    const buy = shortageLines.filter(
        (line) => actionKind(line.recommended_action) === 'buy',
    ).length;
    const make = shortageLines.filter(
        (line) => actionKind(line.recommended_action) === 'make',
    ).length;

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="mrp-summary-cards"
        >
            <KpiCard
                title={t('page.mrp.kpi.analyzed')}
                icon={Boxes}
                iconColor="text-muted-foreground"
                formattedValue={count(run?.total_items_analyzed ?? 0)}
            />
            <KpiCard
                title={t('page.mrp.kpi.shortage')}
                icon={FileText}
                iconColor="text-destructive-foreground"
                formattedValue={count(run?.shortage_items_count ?? 0)}
            />
            <KpiCard
                title={t('page.mrp.kpi.buy')}
                icon={ShoppingCart}
                iconColor="text-info"
                formattedValue={count(buy)}
            />
            <KpiCard
                title={t('page.mrp.kpi.make')}
                icon={Factory}
                iconColor="text-warning"
                formattedValue={count(make)}
            />
        </div>
    );
}
