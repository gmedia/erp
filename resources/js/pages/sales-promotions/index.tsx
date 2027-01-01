'use client';

import { DataTablePagination } from '@/components/common/DataTablePagination';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { SalesPromotionEvaluator } from '@/components/sales-promotions/SalesPromotionEvaluator';
import { SalesPromotionFormDialog } from '@/components/sales-promotions/SalesPromotionFormDialog';
import {
    PROMOTION_STATUS_VARIANT,
    promotionDiscountText,
    promotionWindowText,
} from '@/components/sales-promotions/display';
import {
    APPLIES_TO_OPTIONS,
    DISCOUNT_TYPES,
    promotionStatus,
    type SalesPromotion,
} from '@/components/sales-promotions/types';
import {
    useSalesPromotionMutations,
    useSalesPromotionsList,
} from '@/components/sales-promotions/useSalesPromotions';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useDebounce } from '@/hooks/useDebounce';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { Plus, Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate } from 'react-router-dom';

export default function SalesPromotionsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const { create, remove } = useSalesPromotionMutations();

    const [searchInput, setSearchInput] = useState('');
    const debouncedSearch = useDebounce(searchInput, 300);
    const [statusFilter, setStatusFilter] = useState('all');
    const [discountTypeFilter, setDiscountTypeFilter] = useState('all');
    const [appliesToFilter, setAppliesToFilter] = useState('any');
    const [activeOn, setActiveOn] = useState('');
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const [formOpen, setFormOpen] = useState(false);
    const [deleteTarget, setDeleteTarget] = useState<SalesPromotion | null>(
        null,
    );

    const canCreate = can('sales_promotion.create');
    const canDelete = can('sales_promotion.delete');

    const query = useSalesPromotionsList({
        search: debouncedSearch,
        is_active:
            statusFilter === 'active'
                ? '1'
                : statusFilter === 'inactive'
                  ? '0'
                  : '',
        discount_type: discountTypeFilter === 'all' ? '' : discountTypeFilter,
        applies_to: appliesToFilter === 'any' ? '' : appliesToFilter,
        active_on: activeOn,
        page,
        per_page: perPage,
    });

    const rows = query.data?.data ?? [];
    const meta = query.data?.meta;
    const pagination = useMemo(() => {
        const currentPage = meta?.current_page ?? page;
        const currentPerPage = meta?.per_page ?? perPage;
        const total = meta?.total ?? 0;

        return {
            page: currentPage,
            per_page: currentPerPage,
            total,
            last_page: meta?.last_page ?? 1,
            from:
                meta?.from ??
                (total === 0 ? 0 : (currentPage - 1) * currentPerPage + 1),
            to: meta?.to ?? Math.min(currentPage * currentPerPage, total),
        };
    }, [meta, page, perPage]);

    const resetFilters = () => {
        setSearchInput('');
        setStatusFilter('all');
        setDiscountTypeFilter('all');
        setAppliesToFilter('any');
        setActiveOn('');
        setPage(1);
    };

    const statusBadge = (promotion: SalesPromotion) => {
        const status = promotionStatus(promotion);

        return (
            <Badge variant={PROMOTION_STATUS_VARIANT[status]}>
                {t(`sales_promotions.status.${status}`)}
            </Badge>
        );
    };

    const usageText = (promotion: SalesPromotion) =>
        promotion.max_total_uses !== null
            ? t('sales_promotions.usage.used_of_max', {
                  used: String(promotion.used_count),
                  max: String(promotion.max_total_uses),
              })
            : t('sales_promotions.usage.used', {
                  used: String(promotion.used_count),
              });

    return (
        <>
            <Helmet>
                <title>{t('sales_promotions.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('sales_promotions.title'),
                        href: '/sales-promotions',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('sales_promotions.title')}
                        description={t('sales_promotions.description')}
                        actions={
                            canCreate ? (
                                <Button
                                    type="button"
                                    onClick={() => setFormOpen(true)}
                                >
                                    <Plus className="size-3.5" />
                                    {t('sales_promotions.new_promotion')}
                                </Button>
                            ) : undefined
                        }
                    />

                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('sales_promotions.load_error')}
                        />
                    ) : null}

                    <Card className="gap-3 py-4">
                        <CardContent className="space-y-3 px-4">
                            <div className="grid gap-2 md:grid-cols-2 lg:grid-cols-5">
                                <div className="relative">
                                    <Search
                                        aria-hidden="true"
                                        className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                                    />
                                    <Input
                                        aria-label={t(
                                            'sales_promotions.search_placeholder',
                                        )}
                                        className="rounded-lg pl-8"
                                        placeholder={t(
                                            'sales_promotions.search_placeholder',
                                        )}
                                        value={searchInput}
                                        onChange={(event) => {
                                            setSearchInput(event.target.value);
                                            setPage(1);
                                        }}
                                    />
                                </div>
                                <Select
                                    value={statusFilter}
                                    onValueChange={(value) => {
                                        setStatusFilter(value);
                                        setPage(1);
                                    }}
                                >
                                    <SelectTrigger
                                        aria-label={t(
                                            'sales_promotions.filter_status',
                                        )}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            {t(
                                                'sales_promotions.filter_all_statuses',
                                            )}
                                        </SelectItem>
                                        <SelectItem value="active">
                                            {t(
                                                'sales_promotions.filter_active',
                                            )}
                                        </SelectItem>
                                        <SelectItem value="inactive">
                                            {t(
                                                'sales_promotions.filter_inactive',
                                            )}
                                        </SelectItem>
                                    </SelectContent>
                                </Select>
                                <Select
                                    value={discountTypeFilter}
                                    onValueChange={(value) => {
                                        setDiscountTypeFilter(value);
                                        setPage(1);
                                    }}
                                >
                                    <SelectTrigger
                                        aria-label={t(
                                            'sales_promotions.filter_discount_type',
                                        )}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">
                                            {t(
                                                'sales_promotions.filter_all_types',
                                            )}
                                        </SelectItem>
                                        {DISCOUNT_TYPES.map((type) => (
                                            <SelectItem key={type} value={type}>
                                                {t(
                                                    `sales_promotions.type.${type}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <Select
                                    value={appliesToFilter}
                                    onValueChange={(value) => {
                                        setAppliesToFilter(value);
                                        setPage(1);
                                    }}
                                >
                                    <SelectTrigger
                                        aria-label={t(
                                            'sales_promotions.filter_applies_to',
                                        )}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="any">
                                            {t(
                                                'sales_promotions.filter_all_targets',
                                            )}
                                        </SelectItem>
                                        {APPLIES_TO_OPTIONS.map((option) => (
                                            <SelectItem
                                                key={option}
                                                value={option}
                                            >
                                                {t(
                                                    `sales_promotions.applies.${option}`,
                                                )}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <div className="flex gap-2">
                                    <Input
                                        type="date"
                                        aria-label={t(
                                            'sales_promotions.column.window',
                                        )}
                                        value={activeOn}
                                        onChange={(event) => {
                                            setActiveOn(event.target.value);
                                            setPage(1);
                                        }}
                                    />
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        onClick={resetFilters}
                                    >
                                        {t('sales_promotions.filter_reset')}
                                    </Button>
                                </div>
                            </div>
                        </CardContent>
                    </Card>

                    {canCreate ? <SalesPromotionEvaluator /> : null}

                    <Card className="gap-0 overflow-hidden py-0">
                        <CardContent className="px-0">
                            <div className="hidden overflow-x-auto md:block">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.code',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.name',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.discount',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.applies_to',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.window',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.usage',
                                                )}
                                            </TableHead>
                                            <TableHead>
                                                {t(
                                                    'sales_promotions.column.status',
                                                )}
                                            </TableHead>
                                            <TableHead className="text-right">
                                                {t(
                                                    'sales_promotions.column.actions',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {query.isLoading ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={8}
                                                    className="py-6 text-center text-muted-foreground"
                                                >
                                                    {t(
                                                        'sales_promotions.loading',
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : rows.length === 0 ? (
                                            <TableRow>
                                                <TableCell
                                                    colSpan={8}
                                                    className="py-6 text-center text-muted-foreground"
                                                >
                                                    {t(
                                                        'sales_promotions.empty',
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            rows.map((promotion) => (
                                                <TableRow key={promotion.ulid}>
                                                    <TableCell className="font-medium">
                                                        {promotion.code}
                                                    </TableCell>
                                                    <TableCell>
                                                        {promotion.name}
                                                    </TableCell>
                                                    <TableCell className="tabular-nums">
                                                        {promotionDiscountText(
                                                            promotion,
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {t(
                                                            `sales_promotions.applies.${promotion.applies_to}`,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-xs whitespace-nowrap">
                                                        {promotionWindowText(
                                                            promotion,
                                                            t(
                                                                'sales_promotions.detail.no_window',
                                                            ),
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="tabular-nums">
                                                        {usageText(promotion)}
                                                    </TableCell>
                                                    <TableCell>
                                                        {statusBadge(promotion)}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <div className="flex justify-end gap-1">
                                                            <Button
                                                                variant="secondary"
                                                                size="sm"
                                                                asChild
                                                            >
                                                                <Link
                                                                    to={`/sales-promotions/${promotion.ulid}`}
                                                                >
                                                                    {t(
                                                                        'sales_promotions.action.view',
                                                                    )}
                                                                </Link>
                                                            </Button>
                                                            {canDelete ? (
                                                                <Button
                                                                    variant="destructive-soft"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        setDeleteTarget(
                                                                            promotion,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'sales_promotions.action.delete',
                                                                    )}
                                                                </Button>
                                                            ) : null}
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            ))
                                        )}
                                    </TableBody>
                                </Table>
                            </div>

                            <div className="space-y-2 p-3 md:hidden">
                                {query.isLoading ? (
                                    <p className="py-4 text-center text-sm text-muted-foreground">
                                        {t('sales_promotions.loading')}
                                    </p>
                                ) : rows.length === 0 ? (
                                    <p className="py-4 text-center text-sm text-muted-foreground">
                                        {t('sales_promotions.empty')}
                                    </p>
                                ) : (
                                    rows.map((promotion) => (
                                        <div
                                            key={promotion.ulid}
                                            className="space-y-2 rounded-xl bg-secondary p-3"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-medium break-words">
                                                        {promotion.code}
                                                    </p>
                                                    <p className="text-sm break-words text-muted-foreground">
                                                        {promotion.name}
                                                    </p>
                                                </div>
                                                {statusBadge(promotion)}
                                            </div>
                                            <div className="grid grid-cols-2 gap-2 text-xs">
                                                <div>
                                                    <p className="text-muted-foreground">
                                                        {t(
                                                            'sales_promotions.column.discount',
                                                        )}
                                                    </p>
                                                    <p className="font-medium tabular-nums">
                                                        {promotionDiscountText(
                                                            promotion,
                                                        )}
                                                    </p>
                                                </div>
                                                <div>
                                                    <p className="text-muted-foreground">
                                                        {t(
                                                            'sales_promotions.column.usage',
                                                        )}
                                                    </p>
                                                    <p className="font-medium tabular-nums">
                                                        {usageText(promotion)}
                                                    </p>
                                                </div>
                                                <div className="col-span-2">
                                                    <p className="text-muted-foreground">
                                                        {t(
                                                            'sales_promotions.column.window',
                                                        )}
                                                    </p>
                                                    <p className="font-medium">
                                                        {promotionWindowText(
                                                            promotion,
                                                            t(
                                                                'sales_promotions.detail.no_window',
                                                            ),
                                                        )}
                                                    </p>
                                                </div>
                                            </div>
                                            <div className="flex flex-wrap gap-2">
                                                <Button
                                                    variant="secondary"
                                                    size="sm"
                                                    asChild
                                                >
                                                    <Link
                                                        to={`/sales-promotions/${promotion.ulid}`}
                                                    >
                                                        {t(
                                                            'sales_promotions.action.view',
                                                        )}
                                                    </Link>
                                                </Button>
                                                {canDelete ? (
                                                    <Button
                                                        variant="destructive-soft"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDeleteTarget(
                                                                promotion,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'sales_promotions.action.delete',
                                                        )}
                                                    </Button>
                                                ) : null}
                                            </div>
                                        </div>
                                    ))
                                )}
                            </div>

                            <div className="border-t px-3 py-2">
                                <DataTablePagination
                                    pagination={pagination}
                                    onPageChange={setPage}
                                    onPageSizeChange={(nextPerPage) => {
                                        setPerPage(nextPerPage);
                                        setPage(1);
                                    }}
                                    disabled={query.isLoading}
                                />
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </AppLayout>

            {formOpen ? (
                <SalesPromotionFormDialog
                    open={formOpen}
                    onOpenChange={setFormOpen}
                    isSaving={create.isPending}
                    onSubmit={(payload) =>
                        create.mutate(payload, {
                            onSuccess: (created) => {
                                setFormOpen(false);
                                void navigate(
                                    `/sales-promotions/${created.ulid}`,
                                );
                            },
                        })
                    }
                />
            ) : null}

            <DeleteConfirmationDialog<SalesPromotion>
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !remove.isPending) {
                        setDeleteTarget(null);
                    }
                }}
                item={deleteTarget}
                isLoading={remove.isPending}
                title={t('sales_promotions.delete_title')}
                getDeleteMessage={(promotion) =>
                    t('sales_promotions.delete_description', {
                        code: promotion.code,
                    })
                }
                onConfirm={() => {
                    if (deleteTarget === null) {
                        return;
                    }

                    remove.mutate(deleteTarget.ulid, {
                        onSuccess: () => setDeleteTarget(null),
                    });
                }}
            />
        </>
    );
}
