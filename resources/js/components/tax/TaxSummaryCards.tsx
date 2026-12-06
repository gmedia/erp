'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { formatRupiah } from '@/utils/formatters';
import { type LucideIcon } from 'lucide-react';

export interface TaxSummaryItem {
    key: string;
    title: string;
    icon: LucideIcon;
    value: string | number;
    hint?: string;
}

const MUTED_ICON = 'text-muted-foreground';

export function TaxSummaryCards({
    items,
    formatValue = formatRupiah,
}: Readonly<{
    items: TaxSummaryItem[];
    formatValue?: (value: string | number) => string;
}>) {
    return (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {items.map((item) => (
                <KpiCard
                    key={item.key}
                    title={item.title}
                    icon={item.icon}
                    formattedValue={formatValue(item.value)}
                    iconColor={MUTED_ICON}
                    hint={item.hint}
                />
            ))}
        </div>
    );
}
