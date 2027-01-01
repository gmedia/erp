'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { purchaseRfqColumns } from '@/components/purchase-rfqs/PurchaseRfqColumns';
import { createPurchaseRfqFilterFields } from '@/components/purchase-rfqs/PurchaseRfqFilters';
import { PurchaseRfqFormDialog } from '@/components/purchase-rfqs/PurchaseRfqFormDialog';
import type { PurchaseRfq } from '@/components/purchase-rfqs/types';
import {
    PURCHASE_RFQ_ENDPOINT,
    PURCHASE_RFQ_QUERY_KEY,
    usePurchaseRfqMutations,
} from '@/components/purchase-rfqs/usePurchaseRfqs';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate } from 'react-router-dom';

const LIST_PARAMS = {
    status: 'status',
} as const;

const FILTER_FIELDS = createPurchaseRfqFilterFields();

export default function PurchaseRfqsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const [formOpen, setFormOpen] = useState(false);
    const { create } = usePurchaseRfqMutations();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<PurchaseRfq>({
            endpoint: PURCHASE_RFQ_ENDPOINT,
            queryKey: PURCHASE_RFQ_QUERY_KEY,
            params: LIST_PARAMS,
        });

    return (
        <>
            <Helmet>
                <title>{t('purchase_rfq.ui.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('purchase_rfq.ui.title'),
                        href: '/purchase-rfqs',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('purchase_rfq.ui.title')}
                        description={t('purchase_rfq.ui.description')}
                        actions={
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => void query.refetch()}
                                disabled={query.isFetching}
                            >
                                <RefreshCw className="size-3.5" />
                                {t('purchase_rfq.ui.refresh')}
                            </Button>
                        }
                    />
                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t('purchase_rfq.ui.load_error')}
                        />
                    ) : null}
                    <DataTable<PurchaseRfq>
                        columns={purchaseRfqColumns}
                        data={rows}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={filters}
                        onFilterChange={applyFilters}
                        onResetFilters={reset}
                        filterFields={FILTER_FIELDS}
                        searchPlaceholder={t(
                            'purchase_rfq.ui.search_placeholder',
                        )}
                        onAdd={
                            can('purchase_rfq.create')
                                ? () => setFormOpen(true)
                                : undefined
                        }
                        onView={(rfq) => navigate(`/purchase-rfqs/${rfq.ulid}`)}
                        emptyState={t('purchase_rfq.ui.empty')}
                    />
                </div>
            </AppLayout>

            {formOpen ? (
                <PurchaseRfqFormDialog
                    onClose={() => setFormOpen(false)}
                    onSubmit={async (payload) => {
                        const created = await create.mutateAsync(payload);
                        setFormOpen(false);
                        void navigate(`/purchase-rfqs/${created.ulid}`);
                    }}
                />
            ) : null}
        </>
    );
}
