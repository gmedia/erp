'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { ColumnDef } from '@tanstack/react-table';
import type { AutoDocRule } from './types';

function CompanyCell({
    rule,
    side,
}: Readonly<{ rule: AutoDocRule; side: 'buyer' | 'seller' }>) {
    const company = side === 'buyer' ? rule.buyer_company : rule.seller_company;
    const branch = side === 'buyer' ? rule.buyer_branch : rule.seller_branch;

    return (
        <div className="max-w-56 min-w-0">
            <div
                className="truncate font-medium text-foreground"
                title={company?.name ?? undefined}
            >
                {company ? `${company.code} - ${company.name}` : '���'}
            </div>
            {branch ? (
                <div className="truncate text-xs text-muted-foreground">
                    {branch.name}
                </div>
            ) : null}
        </div>
    );
}

function RuleFlags({ rule }: Readonly<{ rule: AutoDocRule }>) {
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap gap-1">
            <Badge variant={rule.is_enabled ? 'success' : 'neutral'}>
                {t(
                    rule.is_enabled
                        ? 'intercompany_auto_docs.flag.enabled'
                        : 'intercompany_auto_docs.flag.disabled',
                )}
            </Badge>
            {rule.auto_generate_so_from_po ? (
                <Badge variant="info">
                    {t('intercompany_auto_docs.flag.auto_so')}
                </Badge>
            ) : null}
            {rule.auto_generate_bill_from_invoice ? (
                <Badge variant="info">
                    {t('intercompany_auto_docs.flag.auto_bill')}
                </Badge>
            ) : null}
        </div>
    );
}

export const autoDocRuleColumns: ColumnDef<AutoDocRule>[] = [
    financeColumn<AutoDocRule>({
        id: 'buyer_company',
        accessorFn: (rule) => rule.buyer_company?.name ?? '',
        label: {
            key: 'intercompany_auto_docs.column.buyer_company',
            fallback: 'Buyer Company',
        },
        mobile: 'title',
        identity: true,
        cell: (rule) => <CompanyCell rule={rule} side="buyer" />,
    }),
    financeColumn<AutoDocRule>({
        id: 'seller_company',
        accessorFn: (rule) => rule.seller_company?.name ?? '',
        label: {
            key: 'intercompany_auto_docs.column.seller_company',
            fallback: 'Seller Company',
        },
        mobile: 'subtitle',
        cell: (rule) => <CompanyCell rule={rule} side="seller" />,
    }),
    financeColumn<AutoDocRule>({
        id: 'flags',
        accessorFn: (rule) => (rule.is_enabled ? 'enabled' : 'disabled'),
        label: {
            key: 'intercompany_auto_docs.column.flags',
            fallback: 'Opt-in Flags',
        },
        mobile: 'badge',
        cell: (rule) => <RuleFlags rule={rule} />,
    }),
    financeColumn<AutoDocRule>({
        id: 'notes',
        accessorKey: 'notes',
        label: {
            key: 'intercompany_auto_docs.column.notes',
            fallback: 'Notes',
        },
        mobile: 'detail',
        cell: (rule) => (
            <span className="line-clamp-2 text-muted-foreground">
                {rule.notes ?? '���'}
            </span>
        ),
    }),
    financeActionsColumn<AutoDocRule>(),
];
