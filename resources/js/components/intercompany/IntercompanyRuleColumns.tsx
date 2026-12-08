'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { createMetaColumn } from '@/components/hr-overtime/hr-overtime-helpers';
import { createTextColumn } from '@/utils/columns';
import type { ColumnDef } from '@tanstack/react-table';
import { IntercompanyActiveBadge } from './IntercompanyBadges';
import type { IntercompanyRuleItem } from './intercompany-helpers';

export function createIntercompanyRuleColumns(): ColumnDef<IntercompanyRuleItem>[] {
    return [
        createTextColumn<IntercompanyRuleItem>({
            accessorKey: 'name',
            label: { key: 'page.intercompany.rule.name', fallback: 'Name' },
            mobile: 'title',
            primary: true,
        }),
        createMetaColumn<IntercompanyRuleItem>({
            id: 'rule_type',
            accessor: 'rule_type',
            label: {
                key: 'page.intercompany.rule.rule_type',
                fallback: 'Rule type',
            },
            mobile: 'subtitle',
            cell: ({ row }) => (
                <LabelText
                    label={{
                        key: `page.intercompany.rule_type.${row.original.rule_type}`,
                        fallback: row.original.rule_type,
                    }}
                />
            ),
        }),
        createTextColumn<IntercompanyRuleItem>({
            accessorKey: 'source_account_code',
            label: {
                key: 'page.intercompany.rule.source_account_code',
                fallback: 'Source account',
            },
            mobile: 'detail',
        }),
        createTextColumn<IntercompanyRuleItem>({
            accessorKey: 'target_account_code',
            label: {
                key: 'page.intercompany.rule.target_account_code',
                fallback: 'Target account',
            },
            mobile: 'detail',
        }),
        createMetaColumn<IntercompanyRuleItem>({
            id: 'is_active',
            accessor: 'is_active',
            label: {
                key: 'page.intercompany.column.status',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <IntercompanyActiveBadge active={row.original.is_active} />
            ),
        }),
        createTextColumn<IntercompanyRuleItem>({
            accessorKey: 'notes',
            label: { key: 'page.intercompany.rule.notes', fallback: 'Notes' },
            mobile: 'detail',
        }),
        // Sel aksi dibangun oleh DataTable (menu desktop = kartu ponsel).
        { id: 'actions', enableHiding: false, size: 56 },
    ];
}
