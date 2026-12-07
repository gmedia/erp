'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { LabelText } from '@/components/common/TranslatedText';
import { FxActiveBadge } from '@/components/fx/FxStatusBadge';
import { Badge } from '@/components/ui/badge';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { createTextColumn } from '@/utils/columns';
import { handleApiError } from '@/utils/errorHandling';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { type ColumnDef } from '@tanstack/react-table';
import { useState } from 'react';

export interface Currency {
    id: number;
    ulid: string;
    code: string;
    name: string;
    symbol: string;
    decimal_places: number;
    is_base: boolean;
    is_active: boolean;
}

const QUERY_KEY = ['currencies'];

/** Katalog mata uang kecil: satu halaman tanpa paginasi/filter server. */
function singlePage(total: number) {
    return {
        page: 1,
        per_page: Math.max(total, 1),
        total,
        last_page: 1,
        from: total > 0 ? 1 : 0,
        to: total,
    };
}

const headerMeta = (key: string, fallback: string) => ({
    headerLabel: { key, fallback },
    mobileLabel: { key, fallback },
    mobile: 'detail' as const,
});

export function CurrenciesTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('currency.edit');
    const queryClient = useQueryClient();
    const [pendingUlid, setPendingUlid] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: QUERY_KEY,
        queryFn: async () => {
            const response = await axiosInstance.get<{ data: Currency[] }>(
                '/api/currencies',
                { params: { per_page: 100 } },
            );

            return response.data.data;
        },
    });

    const toggleActive = async (item: Currency, next: boolean) => {
        setPendingUlid(item.ulid);
        try {
            await axiosInstance.put(`/api/currencies/${item.ulid}`, {
                is_active: next,
            });
            await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
        } catch (error: unknown) {
            handleApiError(error, t('fx.currency.toggle_failed'));
        } finally {
            setPendingUlid(null);
        }
    };

    const columns: ColumnDef<Currency>[] = [
        createTextColumn<Currency>({
            accessorKey: 'code',
            label: { key: 'fx.column.currency_code', fallback: 'Code' },
            mobile: 'title',
        }),
        createTextColumn<Currency>({
            accessorKey: 'name',
            label: { key: 'fx.column.currency_name', fallback: 'Name' },
            mobile: 'subtitle',
        }),
        createTextColumn<Currency>({
            accessorKey: 'symbol',
            label: { key: 'fx.column.currency_symbol', fallback: 'Symbol' },
            mobile: 'detail',
        }),
        {
            id: 'decimal_places',
            accessorKey: 'decimal_places',
            header: () => (
                <LabelText
                    label={{
                        key: 'fx.column.decimal_places',
                        fallback: 'Decimals',
                    }}
                />
            ),
            meta: headerMeta('fx.column.decimal_places', 'Decimals'),
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {row.original.decimal_places}
                </span>
            ),
        },
        {
            id: 'is_base',
            accessorKey: 'is_base',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.base', fallback: 'Base' }}
                />
            ),
            meta: headerMeta('fx.column.base', 'Base'),
            cell: ({ row }) =>
                row.original.is_base ? (
                    <Badge variant="info">
                        <LabelText
                            label={{
                                key: 'fx.currency.base_badge',
                                fallback: 'Base',
                            }}
                        />
                    </Badge>
                ) : null,
        },
        {
            id: 'is_active',
            accessorKey: 'is_active',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.status', fallback: 'Status' }}
                />
            ),
            meta: headerMeta('fx.column.status', 'Status'),
            cell: ({ row }) => {
                const item = row.original;
                // Basis tidak boleh dinonaktifkan; tanpa izin `currency.edit` hanya status yang tampil.
                const locked = item.is_base || !canEdit;
                return (
                    <div className="flex items-center gap-2">
                        <Switch
                            checked={item.is_active}
                            disabled={locked || pendingUlid === item.ulid}
                            onCheckedChange={(next) => toggleActive(item, next)}
                            aria-label={item.code}
                        />
                        <FxActiveBadge active={item.is_active} />
                    </div>
                );
            },
        },
    ];

    const rows = data ?? [];

    return (
        <DataTable<Currency>
            columns={columns}
            data={rows}
            pagination={singlePage(rows.length)}
            onPageChange={() => undefined}
            onPageSizeChange={() => undefined}
            onSearchChange={() => undefined}
            isLoading={isLoading}
            filterValue=""
            filters={{}}
            onFilterChange={() => undefined}
            onResetFilters={() => undefined}
            filterFields={[]}
            exportEndpoint=""
            entityName="Currency"
            searchPlaceholder={t('fx.search_placeholder')}
        />
    );
}
