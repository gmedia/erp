'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { LabelText } from '@/components/common/TranslatedText';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { formatDate } from '@/lib/utils';
import type { MrpRunItem } from '@/types/manufacturing-mrp';
import { useQuery } from '@tanstack/react-query';
import { Play, Zap } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    EMPTY_LINE_FILTERS,
    MRP_ACTION_KINDS,
    MRP_API_ENDPOINT,
    MRP_RUNS_QUERY_KEY,
    collectDrafts,
    filterLines,
    isGeneratable,
    mrpDetailQueryKey,
    mrpRunPath,
    productionOrderSearchPath,
    purchaseRequestSearchPath,
    type MrpLineFilters,
} from './mrp-helpers';
import { MrpGenerateDialog } from './MrpGenerateDialog';
import { createMrpLineColumns } from './MrpLineColumns';
import { MrpRunFormDialog } from './MrpRunFormDialog';
import { MrpSummaryCards } from './MrpSummaryCards';

const DEFAULT_PAGE_SIZE = 15;
const HISTORY_LIMIT = 50;

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.mrp.search_placeholder',
                fallback: 'Search product or warehouse...',
            },
        ),
        createSelectFilterField(
            'type',
            {
                key: 'page.mrp.column.recommendation',
                fallback: 'Recommendation',
            },
            MRP_ACTION_KINDS.map((kind) => ({
                value: kind,
                label: { key: `page.mrp.action.${kind}`, fallback: kind },
            })),
            { key: 'page.mrp.all_types', fallback: 'All types' },
        ),
        createSelectFilterField(
            'shortage_only',
            { key: 'page.mrp.filter.shortage', fallback: 'Shortage' },
            [
                {
                    value: '1',
                    label: {
                        key: 'page.mrp.filter.shortage_only',
                        fallback: 'Shortage only',
                    },
                },
            ],
            { key: 'page.mrp.filter.all_lines', fallback: 'All lines' },
        ),
    ];
}

/** Badge nomor draf; menjadi tautan hanya bila pengguna berizin pada modul tujuan (tanpa jalan buntu 403). */
function DraftBadge({
    number,
    to,
    variant,
}: Readonly<{
    number: string;
    to: string | null;
    variant: 'info' | 'warning';
}>) {
    const badge = <Badge variant={variant}>{number}</Badge>;

    return to === null ? badge : <Link to={to}>{badge}</Link>;
}

/** Planner MRP: pilih/jalankan run, telusuri kebutuhan-pasokan-kekurangan, dan hasilkan draf dokumen. */
export function MrpPlanner() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);
    const [formOpen, setFormOpen] = useState(false);
    const [generateOpen, setGenerateOpen] = useState(false);
    const [filters, setFilters] = useState<MrpLineFilters>(() => ({
        ...EMPTY_LINE_FILTERS,
        search:
            new URLSearchParams(globalThis.location.search).get('search') ?? '',
    }));
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState<number>(DEFAULT_PAGE_SIZE);

    const history = useQuery({
        queryKey: [...MRP_RUNS_QUERY_KEY, 'history'],
        queryFn: async () => {
            const response = await axiosInstance.get(MRP_API_ENDPOINT, {
                params: { per_page: HISTORY_LIMIT },
            });

            return (response.data?.data ?? []) as MrpRunItem[];
        },
    });
    const runs = history.data ?? [];
    // Tanpa pilihan eksplisit, run terbaru (urutan id turun) otomatis dipilih.
    const activeUlid = selectedUlid ?? runs[0]?.ulid ?? null;

    const detail = useQuery({
        queryKey: mrpDetailQueryKey(activeUlid),
        enabled: activeUlid !== null,
        queryFn: async () => {
            const response = await axiosInstance.get(
                mrpRunPath({ ulid: activeUlid as string }),
            );

            return response.data?.data as MrpRunItem;
        },
    });
    const run = detail.data ?? null;
    const lines = useMemo(() => run?.lines ?? [], [run]);

    const metaParts = run
        ? [
              t('page.mrp.meta.horizon', {
                  date: formatDate(run.horizon_date),
              }),
              run.branch?.name,
              run.warehouse?.name,
          ].filter((part): part is string => Boolean(part))
        : [];
    const pendingCount = lines.filter(isGeneratable).length;
    const drafts = useMemo(() => collectDrafts(lines), [lines]);
    const filtered = useMemo(
        () => filterLines(lines, filters),
        [lines, filters],
    );
    const lastPage = Math.max(1, Math.ceil(filtered.length / perPage));
    const currentPage = Math.min(page, lastPage);
    const pageRows = filtered.slice(
        (currentPage - 1) * perPage,
        currentPage * perPage,
    );

    const columns = useMemo(() => createMrpLineColumns(), []);
    const filterFields = useMemo(() => createFilterFields(), []);
    const canCreate = can('mrp_run.create');
    const canGenerate = can('mrp_run.generate');

    const updateFilters = (next: Partial<MrpLineFilters>) => {
        setFilters((previous) => ({ ...previous, ...next }));
        setPage(1);
    };

    return (
        <div className="flex flex-col gap-3">
            <div
                className="flex flex-col gap-2 sm:flex-row sm:items-center"
                data-testid="mrp-toolbar"
            >
                <Select
                    value={activeUlid ?? ''}
                    onValueChange={(next) => {
                        setSelectedUlid(next);
                        setPage(1);
                    }}
                    disabled={runs.length === 0}
                >
                    <SelectTrigger
                        className="w-full sm:w-80"
                        aria-label={t('page.mrp.run_selector')}
                        data-testid="mrp-run-selector"
                    >
                        <SelectValue placeholder={t('page.mrp.no_runs')} />
                    </SelectTrigger>
                    <SelectContent>
                        {runs.map((item) => (
                            <SelectItem key={item.ulid} value={item.ulid}>
                                {`${item.run_number} · ${formatDate(item.horizon_date)}`}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <div className="flex flex-col gap-2 sm:ml-auto sm:flex-row">
                    {canGenerate ? (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={
                                run === null ||
                                detail.isError ||
                                pendingCount === 0
                            }
                            onClick={() => setGenerateOpen(true)}
                        >
                            <Zap className="size-4" />
                            {t('page.mrp.action.generate')}
                        </Button>
                    ) : null}
                    {canCreate ? (
                        <Button type="button" onClick={() => setFormOpen(true)}>
                            <Play className="size-4" />
                            {t('page.mrp.action.run')}
                        </Button>
                    ) : null}
                </div>
            </div>

            {history.isError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="mrp-history-error"
                >
                    <AlertDescription>
                        {t('page.mrp.error.history')}
                    </AlertDescription>
                </Alert>
            ) : null}

            {detail.isError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="mrp-detail-error"
                >
                    <AlertDescription>
                        {t('page.mrp.error.detail')}
                    </AlertDescription>
                </Alert>
            ) : null}

            {run ? (
                <div
                    className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
                    data-testid="mrp-run-meta"
                >
                    <Badge
                        variant={
                            run.status === 'completed' ? 'info' : 'success'
                        }
                    >
                        <LabelText
                            label={{
                                key: `page.mrp.status.${run.status}`,
                                fallback: run.status,
                            }}
                        />
                    </Badge>
                    {metaParts.map((part, index) => (
                        <span key={part}>
                            {index < metaParts.length - 1 ? `${part} ·` : part}
                        </span>
                    ))}
                </div>
            ) : null}

            {history.isError || detail.isError ? null : (
                <MrpSummaryCards
                    run={run}
                    lines={lines}
                    isLoading={history.isLoading || detail.isLoading}
                />
            )}

            {drafts.purchaseRequests.length + drafts.productionOrders.length >
            0 ? (
                <div
                    className="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm"
                    data-testid="mrp-generated-drafts"
                >
                    <span className="font-medium">
                        {t('page.mrp.drafts.title')}
                    </span>
                    {drafts.purchaseRequests.map((request) => (
                        <DraftBadge
                            key={`pr-${request.id}`}
                            variant="info"
                            number={request.pr_number}
                            to={
                                can('purchase_request')
                                    ? purchaseRequestSearchPath(
                                          request.pr_number,
                                      )
                                    : null
                            }
                        />
                    ))}
                    {drafts.productionOrders.map((order) => (
                        <DraftBadge
                            key={`mo-${order.id}`}
                            variant="warning"
                            number={order.order_number}
                            to={
                                can('production_order')
                                    ? productionOrderSearchPath(
                                          order.order_number,
                                      )
                                    : null
                            }
                        />
                    ))}
                </div>
            ) : null}

            <DataTable
                columns={columns}
                data={pageRows}
                pagination={{
                    page: currentPage,
                    per_page: perPage,
                    total: filtered.length,
                    last_page: lastPage,
                    from:
                        filtered.length === 0
                            ? 0
                            : (currentPage - 1) * perPage + 1,
                    to: Math.min(currentPage * perPage, filtered.length),
                }}
                onPageChange={setPage}
                onPageSizeChange={(next) => {
                    setPerPage(next);
                    setPage(1);
                }}
                onSearchChange={(search) => updateFilters({ search })}
                isLoading={history.isLoading || detail.isLoading}
                filterValue={filters.search}
                filters={{ ...filters }}
                onFilterChange={(next) =>
                    updateFilters(next as Partial<MrpLineFilters>)
                }
                onResetFilters={() => {
                    setFilters(EMPTY_LINE_FILTERS);
                    setPage(1);
                }}
                filterFields={filterFields}
                exportEndpoint=""
                entityName={t('page.mrp.entity_name')}
                searchPlaceholder={t('page.mrp.search_placeholder')}
                defaultColumnVisibility={{
                    reserved_qty: false,
                    inbound_mo_qty: false,
                    inbound_po_qty: false,
                }}
            />

            <MrpRunFormDialog
                open={formOpen}
                onOpenChange={setFormOpen}
                onCreated={(created) => {
                    setSelectedUlid(created.ulid);
                    setPage(1);
                }}
            />
            <MrpGenerateDialog
                run={run}
                open={generateOpen}
                pendingCount={pendingCount}
                onOpenChange={setGenerateOpen}
            />
        </div>
    );
}
