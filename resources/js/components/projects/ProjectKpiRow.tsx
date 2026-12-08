'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import {
    CircleCheckBig,
    FolderKanban,
    PauseCircle,
    Wallet,
    type LucideIcon,
} from 'lucide-react';

export interface KpiSpec {
    key: string;
    title: string;
    icon: LucideIcon;
    value: string;
    iconColor: string;
}

/** Baris KPI 2 kolom di ponsel, 4 kolom di desktop (docs/ui-design-rules.md §0.4). */
export function KpiGrid({ items }: Readonly<{ items: KpiSpec[] }>) {
    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="project-kpi-grid"
        >
            {items.map((item) => (
                <KpiCard
                    key={item.key}
                    title={item.title}
                    icon={item.icon}
                    formattedValue={item.value}
                    iconColor={item.iconColor}
                    valueClassName="max-md:text-sm max-md:leading-tight max-md:break-words"
                />
            ))}
        </div>
    );
}

export function ProjectKpiRow({
    total,
    active,
    onHold,
    completed,
    activeContractValue,
}: Readonly<{
    total: number;
    active: number;
    onHold: number;
    completed: number;
    activeContractValue: string;
}>) {
    const { t } = useTranslation();

    return (
        <KpiGrid
            items={[
                {
                    key: 'total',
                    title: t('page.projects.kpi.total'),
                    icon: FolderKanban,
                    value: String(total),
                    iconColor: 'text-muted-foreground',
                },
                {
                    key: 'active',
                    title: t('page.projects.kpi.active'),
                    icon: CircleCheckBig,
                    value: String(active),
                    iconColor: 'text-success',
                },
                {
                    key: 'contract',
                    title: t('page.projects.kpi.active_contract_value'),
                    icon: Wallet,
                    value: activeContractValue,
                    iconColor: 'text-muted-foreground',
                },
                {
                    key: 'attention',
                    title: t('page.projects.kpi.on_hold_completed'),
                    icon: PauseCircle,
                    value: `${onHold} / ${completed}`,
                    iconColor: 'text-warning',
                },
            ]}
        />
    );
}
