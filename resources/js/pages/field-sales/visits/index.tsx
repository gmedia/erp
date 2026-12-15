'use client';

import { DataTablePage } from '@/components/common/DataTablePage';
import {
    createAsyncSelectFilterField,
    createDateFilterFields,
    createSelectFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { OfflineSyncBadge } from '@/components/common/OfflineSyncBadge';
import { LabelText } from '@/components/common/TranslatedText';
import { CancelFieldSalesVisitDialog } from '@/components/field-sales/CancelFieldSalesVisitDialog';
import { CheckInFieldSalesVisitDialog } from '@/components/field-sales/CheckInFieldSalesVisitDialog';
import { CheckOutFieldSalesVisitDialog } from '@/components/field-sales/CheckOutFieldSalesVisitDialog';
import {
    FIELD_SALES_VISIT_QUERY_KEY,
    FIELD_SALES_VISIT_STATUSES,
    FIELD_SALES_VISITS_QUERY_KEY,
    type FieldSalesVisit,
    type FieldSalesVisitCheckInPayload,
    type FieldSalesVisitCheckOutPayload,
    type FieldSalesVisitListResponse,
} from '@/components/field-sales/field-sales-helpers';
import { createFieldSalesVisitColumns } from '@/components/field-sales/FieldSalesVisitColumns';
import { FieldSalesVisitDetailDialog } from '@/components/field-sales/FieldSalesVisitDetailDialog';
import { Button } from '@/components/ui/button';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { type FilterState, useCrudFilters } from '@/hooks/useCrudFilters';
import { useOfflineOperation } from '@/hooks/useOfflineOperation';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import {
    buildFieldSalesCheckInPayload,
    buildFieldSalesCheckOutPayload,
    buildOperationUrl,
} from '@/lib/offline/operations';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MapPin } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';

type FieldSalesVisitFilters = FilterState & {
    status: string;
    sales_user_id: string;
    customer_id: string;
    date_from: string;
    date_to: string;
};

export default function FieldSalesVisitsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { user } = useAuth();
    const queryClient = useQueryClient();

    const [checkInOpen, setCheckInOpen] = useState(false);
    const [checkOutVisit, setCheckOutVisit] = useState<FieldSalesVisit | null>(
        null,
    );
    const [cancelVisit, setCancelVisit] = useState<FieldSalesVisit | null>(
        null,
    );
    const [detailVisit, setDetailVisit] = useState<FieldSalesVisit | null>(
        null,
    );

    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters<FieldSalesVisitFilters>({
        initialFilters: {
            status: '',
            sales_user_id: '',
            customer_id: '',
            date_from: '',
            date_to: '',
        },
    });

    const listQuery = useQuery<FieldSalesVisitListResponse>({
        queryKey: [FIELD_SALES_VISITS_QUERY_KEY, pagination, filters],
        queryFn: async () => {
            const { data } = await axios.get<FieldSalesVisitListResponse>(
                '/api/field-sales/visits',
                {
                    params: {
                        page: pagination.page,
                        per_page: pagination.per_page,
                        ...filters,
                    },
                },
            );

            return data;
        },
    });

    const invalidateVisits = () => {
        void queryClient.invalidateQueries({
            queryKey: [FIELD_SALES_VISITS_QUERY_KEY],
        });
        void queryClient.invalidateQueries({
            queryKey: [FIELD_SALES_VISIT_QUERY_KEY],
        });
    };

    const checkInOperation = useOfflineOperation<{ data: FieldSalesVisit }>();
    const checkOutOperation = useOfflineOperation<{ data: FieldSalesVisit }>();

    const handleCheckIn = async (payload: FieldSalesVisitCheckInPayload) => {
        try {
            const result = await checkInOperation.run({
                operation: 'fieldSales.checkIn',
                body: buildFieldSalesCheckInPayload(payload),
            });

            toast.success(
                result.queued
                    ? t('field_sales.page.check_in.queued')
                    : t('field_sales.page.check_in.success'),
            );
            setCheckInOpen(false);
            invalidateVisits();
        } catch (error) {
            handleApiError(error, t('field_sales.page.check_in.failed'));
        }
    };

    const handleCheckOut = async ({
        ulid,
        payload,
    }: {
        ulid: string;
        payload: FieldSalesVisitCheckOutPayload;
    }) => {
        try {
            const result = await checkOutOperation.run({
                operation: 'fieldSales.checkOut',
                documentId: ulid,
                body: buildFieldSalesCheckOutPayload(payload),
            });

            toast.success(
                result.queued
                    ? t('field_sales.page.check_out.queued')
                    : t('field_sales.page.check_out.success'),
            );
            setCheckOutVisit(null);
            invalidateVisits();
        } catch (error) {
            handleApiError(error, t('field_sales.page.check_out.failed'));
        }
    };

    const cancelMutation = useMutation({
        mutationFn: async ({
            ulid,
            reason,
        }: {
            ulid: string;
            reason: string;
        }) => {
            const { data } = await axios.patch<{ data: FieldSalesVisit }>(
                `/api/field-sales/visits/${ulid}`,
                { status: 'cancelled', reason },
            );

            return data.data;
        },
        onSuccess: () => {
            toast.success(t('field_sales.page.cancel.success'));
            setCancelVisit(null);
            invalidateVisits();
        },
        onError: (error) => {
            handleApiError(error, t('field_sales.page.cancel.failed'));
        },
    });

    const canCreate = can('field_sales_visit.create');
    const canEdit = can('field_sales_visit.edit');
    const canViewAllBranches = can('view_all_branches');
    const currentUserId = user?.id;

    const canCheckOutVisit = (visit: FieldSalesVisit) =>
        canEdit &&
        visit.status === 'checked_in' &&
        (visit.sales_user_id === currentUserId || canViewAllBranches);

    const columns = useMemo(() => createFieldSalesVisitColumns(), []);

    const filterFields = useMemo<FieldDescriptor[]>(() => {
        const fields: FieldDescriptor[] = [
            createSelectFilterField(
                'status',
                {
                    key: 'field_sales.page.columns.status',
                    fallback: 'Status',
                },
                FIELD_SALES_VISIT_STATUSES.map((status) => ({
                    value: status,
                    label: {
                        key: `field_sales.page.status.${status}`,
                        fallback: status,
                    },
                })),
                {
                    key: 'field_sales.page.filter.all_statuses',
                    fallback: 'All statuses',
                },
            ),
        ];

        if (can('user')) {
            fields.push(
                createAsyncSelectFilterField(
                    'sales_user_id',
                    {
                        key: 'field_sales.page.filter.sales_user',
                        fallback: 'Sales',
                    },
                    '/api/users',
                    {
                        key: 'field_sales.page.filter.all_users',
                        fallback: 'All sales',
                    },
                ),
            );
        }

        if (can('customer')) {
            fields.push(
                createAsyncSelectFilterField(
                    'customer_id',
                    {
                        key: 'field_sales.page.filter.customer',
                        fallback: 'Customer',
                    },
                    '/api/customers',
                    {
                        key: 'field_sales.page.filter.all_customers',
                        fallback: 'All customers',
                    },
                ),
            );
        }

        fields.push(
            ...createDateFilterFields([
                {
                    name: 'date_from',
                    label: {
                        key: 'field_sales.page.filter.date_from',
                        fallback: 'Date From',
                    },
                    placeholder: {
                        key: 'field_sales.page.filter.date_from',
                        fallback: 'Date From',
                    },
                },
                {
                    name: 'date_to',
                    label: {
                        key: 'field_sales.page.filter.date_to',
                        fallback: 'Date To',
                    },
                    placeholder: {
                        key: 'field_sales.page.filter.date_to',
                        fallback: 'Date To',
                    },
                },
            ]),
        );

        return fields;
    }, [can]);

    const getExtraActionItems = (visit: FieldSalesVisit) => {
        const items = [
            <DropdownMenuItem
                key="detail"
                onClick={() => setDetailVisit(visit)}
            >
                <LabelText
                    label={{
                        key: 'field_sales.page.actions.detail',
                        fallback: 'Detail',
                    }}
                />
            </DropdownMenuItem>,
        ];

        if (canCheckOutVisit(visit)) {
            items.push(
                <DropdownMenuItem
                    key="check-out"
                    onClick={() => setCheckOutVisit(visit)}
                >
                    <LabelText
                        label={{
                            key: 'field_sales.page.actions.check_out',
                            fallback: 'Check Out',
                        }}
                    />
                </DropdownMenuItem>,
            );
        }

        if (
            canEdit &&
            (visit.status === 'planned' || visit.status === 'checked_in')
        ) {
            items.push(
                <DropdownMenuItem
                    key="cancel"
                    onClick={() => setCancelVisit(visit)}
                >
                    <LabelText
                        label={{
                            key: 'field_sales.page.actions.cancel',
                            fallback: 'Cancel Visit',
                        }}
                    />
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    return (
        <>
            <DataTablePage<FieldSalesVisit, FieldSalesVisitFilters>
                title={{
                    key: 'field_sales.page.title',
                    fallback: 'Field Sales Visits',
                }}
                description={{
                    key: 'field_sales.page.description',
                    fallback:
                        'GPS check-ins, visit photos, and field sales activity trail.',
                }}
                breadcrumbs={[
                    {
                        title: t('field_sales.page.breadcrumb_crm'),
                        href: '#',
                    },
                    {
                        title: t('field_sales.page.title'),
                        href: '/field-sales/visits',
                    },
                ]}
                columns={columns}
                data={listQuery.data?.data ?? []}
                meta={
                    listQuery.data?.meta ?? {
                        current_page: 1,
                        per_page: pagination.per_page,
                        total: 0,
                        last_page: 1,
                    }
                }
                isLoading={listQuery.isLoading}
                filterValue=""
                filters={filters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName="Field Sales Visits"
                onPageChange={handlePageChange}
                onPageSizeChange={handlePageSizeChange}
                onSearchChange={handleSearchChange}
                onFilterChange={handleFilterChange}
                onResetFilters={resetFilters}
                hideSearch
                getExtraActionItems={getExtraActionItems}
            >
                {canCreate && (
                    <div className="flex items-center justify-end gap-2">
                        <OfflineSyncBadge
                            url={buildOperationUrl('fieldSales.checkIn')}
                        />
                        <Button onClick={() => setCheckInOpen(true)}>
                            <MapPin className="size-4" aria-hidden="true" />
                            {t('field_sales.page.check_in_button')}
                        </Button>
                    </div>
                )}
            </DataTablePage>

            <CheckInFieldSalesVisitDialog
                open={checkInOpen}
                onOpenChange={setCheckInOpen}
                onSubmit={(payload) => void handleCheckIn(payload)}
                isLoading={checkInOperation.isPending}
            />

            <CheckOutFieldSalesVisitDialog
                visit={checkOutVisit}
                open={checkOutVisit !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setCheckOutVisit(null);
                    }
                }}
                onSubmit={(payload) => {
                    if (checkOutVisit) {
                        void handleCheckOut({
                            ulid: checkOutVisit.ulid,
                            payload,
                        });
                    }
                }}
                isLoading={checkOutOperation.isPending}
            />

            <CancelFieldSalesVisitDialog
                visit={cancelVisit}
                open={cancelVisit !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setCancelVisit(null);
                    }
                }}
                onSubmit={(reason) => {
                    if (cancelVisit) {
                        cancelMutation.mutate({
                            ulid: cancelVisit.ulid,
                            reason,
                        });
                    }
                }}
                isLoading={cancelMutation.isPending}
            />

            <FieldSalesVisitDetailDialog
                visit={detailVisit}
                open={detailVisit !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDetailVisit(null);
                    }
                }}
                canEdit={canEdit}
                canCheckOut={
                    detailVisit ? canCheckOutVisit(detailVisit) : false
                }
                onCheckOut={(visit) => {
                    setDetailVisit(null);
                    setCheckOutVisit(visit);
                }}
                onCancel={(visit) => {
                    setDetailVisit(null);
                    setCancelVisit(visit);
                }}
            />
        </>
    );
}
