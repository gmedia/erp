'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import api from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { LotSerialDataTable } from './LotSerialDataTable';
import { createProductLotColumns, type ProductLot } from './ProductLotColumns';
import { createLotSerialFilterFields } from './lot-serial-filters';
import { EXPIRING_WINDOW_DAYS } from './lot-serial-helpers';

const DEFAULT_PAGE_SIZE = 15;
const EXPIRING_SEARCH_PLACEHOLDER = {
    key: 'page.product_lots.search_placeholder',
    fallback: 'Search lot, product, or warehouse...',
};

type ExpiringFilters = { search: string };

const matchesSearch = (lot: ProductLot, needle: string): boolean =>
    [
        lot.lot_number,
        lot.product?.code,
        lot.product?.name,
        lot.warehouse?.name,
    ].some((value) => (value ?? '').toLowerCase().includes(needle));

export function ExpiringLotsTab() {
    const [days, setDays] = useState<number>(EXPIRING_WINDOW_DAYS[0]);
    const [filters, setFilters] = useState<ExpiringFilters>({ search: '' });
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState<number>(DEFAULT_PAGE_SIZE);
    const [traceTarget, setTraceTarget] = useState<ProductLot | null>(null);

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

    const filtered = useMemo(() => {
        const needle = filters.search.trim().toLowerCase();

        return (query.data ?? []).filter(
            (lot) => needle === '' || matchesSearch(lot, needle),
        );
    }, [query.data, filters.search]);

    const lastPage = Math.max(1, Math.ceil(filtered.length / perPage));
    const currentPage = Math.min(page, lastPage);
    const pageRows = useMemo(
        () =>
            filtered.slice((currentPage - 1) * perPage, currentPage * perPage),
        [filtered, currentPage, perPage],
    );

    const columns = useMemo(
        () =>
            createProductLotColumns({
                canEdit: false,
                onEdit: () => undefined,
                onTrace: setTraceTarget,
            }),
        [],
    );

    const filterFields = useMemo(
        () => createLotSerialFilterFields(EXPIRING_SEARCH_PLACEHOLDER),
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
                        onClick={() => {
                            setDays(window);
                            setPage(1);
                        }}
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
            <LotSerialDataTable<ProductLot>
                kind="lot"
                entityName="Product Lot"
                columns={columns}
                crud={{
                    data: pageRows,
                    tablePagination: {
                        page: currentPage,
                        per_page: perPage,
                        total: filtered.length,
                        last_page: lastPage,
                        from:
                            filtered.length === 0
                                ? 0
                                : (currentPage - 1) * perPage + 1,
                        to: Math.min(currentPage * perPage, filtered.length),
                    },
                    handlePageChange: setPage,
                    handlePageSizeChange: (next) => {
                        setPerPage(next);
                        setPage(1);
                    },
                    handleSearchChange: (search) => {
                        setFilters({ search });
                        setPage(1);
                    },
                    isLoading: query.isLoading,
                    filterValue: filters.search,
                    filters,
                    handleFilterChange: (next) => {
                        setFilters((prev) => ({ ...prev, ...next }));
                        setPage(1);
                    },
                    resetFilters: () => {
                        setFilters({ search: '' });
                        setPage(1);
                    },
                }}
                filterFields={filterFields}
                defaultColumnVisibility={{}}
                apiEndpoint="/api/product-lots"
                queryKeyPrefix="product-lot-trace"
                traceTarget={traceTarget}
                onTraceTargetChange={setTraceTarget}
                traceTitle={(item) => item.lot_number}
                form={null}
            />
        </div>
    );
}
