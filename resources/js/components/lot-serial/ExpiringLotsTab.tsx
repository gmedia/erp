'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { createTextFilterField } from '@/components/common/filters';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import api from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { EXPIRING_WINDOW_DAYS } from './lot-serial-helpers';
import { createProductLotColumns, type ProductLot } from './ProductLotColumns';

export function ExpiringLotsTab() {
    const [days, setDays] = useState<number>(EXPIRING_WINDOW_DAYS[0]);

    const query = useQuery({
        queryKey: ['product-lots-expiring', days],
        queryFn: async () => {
            const response = await api.get<{ data: ProductLot[] }>(
                '/api/product-lots/expiring',
                { params: { days } },
            );
            return response.data.data;
        },
    });

    const columns = useMemo(
        () =>
            createProductLotColumns({
                canEdit: false,
                onEdit: () => undefined,
                onTrace: () => undefined,
            }),
        [],
    );

    const filterFields = useMemo(
        () => [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                {
                    key: 'page.product_lots.search_placeholder',
                    fallback: 'Search lot, product, or warehouse...',
                },
            ),
        ],
        [],
    );

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
                {EXPIRING_WINDOW_DAYS.map((window) => (
                    <Button
                        key={window}
                        type="button"
                        size="sm"
                        variant={window === days ? 'default' : 'outline'}
                        aria-pressed={window === days}
                        onClick={() => setDays(window)}
                    >
                        <LabelText
                            label={{
                                key: `page.product_lots.window_${window}`,
                                fallback: `${window} days`,
                            }}
                        />
                    </Button>
                ))}
            </div>
            <DataTable<ProductLot>
                columns={columns}
                data={query.data ?? []}
                pagination={{
                    page: 1,
                    per_page: query.data?.length ?? 0,
                    total: query.data?.length ?? 0,
                    last_page: 1,
                    from: query.data?.length ? 1 : 0,
                    to: query.data?.length ?? 0,
                }}
                onPageChange={() => undefined}
                onPageSizeChange={() => undefined}
                onSearchChange={() => undefined}
                isLoading={query.isLoading}
                onFilterChange={() => undefined}
                onResetFilters={() => undefined}
                filterFields={filterFields}
                exportEndpoint=""
                entityName="Product Lot"
            />
        </div>
    );
}
