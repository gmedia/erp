'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import type { CustomFieldDefinition } from '@/types/custom-field';
import { createActionsColumn, createTextColumn } from '@/utils/columns';
import { mobileCardMeta } from '@/utils/mobile-card-meta';
import type { ColumnDef } from '@tanstack/react-table';

const NAME_LABEL = { key: 'column.custom_field_name', fallback: 'Name' };
const CODE_LABEL = { key: 'column.custom_field_code', fallback: 'Key' };
const ENTITY_LABEL = { key: 'column.custom_field_entity', fallback: 'Module' };
const TYPE_LABEL = { key: 'column.custom_field_type', fallback: 'Type' };
const REQUIRED_LABEL = {
    key: 'column.custom_field_required',
    fallback: 'Required',
};
const ACTIVE_LABEL = { key: 'column.custom_field_active', fallback: 'Active' };
const SORT_LABEL = { key: 'column.custom_field_sort', fallback: 'Sort' };

function YesNoBadge({
    value,
    yes,
    no,
}: Readonly<{ value: boolean; yes: string; no: string }>) {
    return (
        <Badge variant={value ? 'success' : 'neutral'}>
            {value ? yes : no}
        </Badge>
    );
}

export function useCustomFieldColumns(): ColumnDef<CustomFieldDefinition>[] {
    const { t } = useTranslation();

    return [
        createTextColumn<CustomFieldDefinition>({
            accessorKey: 'label',
            enableSorting: false,
            label: NAME_LABEL,
            primary: true,
            mobile: 'title',
        }),
        createTextColumn<CustomFieldDefinition>({
            accessorKey: 'code',
            enableSorting: false,
            label: CODE_LABEL,
            mobile: 'detail',
            mobileLabel: CODE_LABEL,
        }),
        {
            accessorKey: 'entity',
            enableSorting: false,
            header: () => <LabelText label={ENTITY_LABEL} />,
            meta: {
                headerLabel: ENTITY_LABEL,
                ...mobileCardMeta('detail', ENTITY_LABEL),
            },
            cell: ({ row }) => (
                <Badge variant="neutral">
                    {t(
                        `form_fields.custom_fields.entity_${row.original.entity}`,
                    )}
                </Badge>
            ),
        },
        {
            accessorKey: 'type',
            enableSorting: false,
            header: () => <LabelText label={TYPE_LABEL} />,
            meta: {
                headerLabel: TYPE_LABEL,
                ...mobileCardMeta('detail', TYPE_LABEL),
            },
            cell: ({ row }) => (
                <Badge variant="neutral">
                    {t(`form_fields.custom_fields.type_${row.original.type}`)}
                </Badge>
            ),
        },
        {
            id: 'required',
            accessorKey: 'required',
            header: () => <LabelText label={REQUIRED_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: REQUIRED_LABEL,
                ...mobileCardMeta('detail', REQUIRED_LABEL),
            },
            cell: ({ row }) => (
                <YesNoBadge
                    value={row.original.required}
                    yes={t('form_fields.custom_fields.yes')}
                    no={t('form_fields.custom_fields.no')}
                />
            ),
        },
        {
            id: 'is_active',
            accessorKey: 'is_active',
            header: () => <LabelText label={ACTIVE_LABEL} />,
            enableSorting: false,
            meta: {
                headerLabel: ACTIVE_LABEL,
                ...mobileCardMeta('badge', ACTIVE_LABEL),
            },
            cell: ({ row }) => (
                <YesNoBadge
                    value={row.original.is_active}
                    yes={t('form_fields.custom_fields.active')}
                    no={t('form_fields.custom_fields.inactive')}
                />
            ),
        },
        {
            id: 'sort_order',
            accessorKey: 'sort_order',
            header: () => (
                <div className="text-right">
                    <LabelText label={SORT_LABEL} />
                </div>
            ),
            enableSorting: false,
            meta: {
                numeric: true,
                headerLabel: SORT_LABEL,
                ...mobileCardMeta('detail', SORT_LABEL),
            },
            cell: ({ row }) => (
                <div className="text-right tabular-nums">
                    {row.original.sort_order}
                </div>
            ),
        },
        createActionsColumn<CustomFieldDefinition>(),
    ];
}
