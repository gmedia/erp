'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { FinanceListPage } from '@/components/finance/FinanceListPage';
import { type FinanceDateFilter } from '@/components/finance/FinanceListToolbar';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import { CustomerDownPaymentApplyDialog } from './CustomerDownPaymentApplyDialog';
import { createCustomerDownPaymentColumns } from './CustomerDownPaymentColumns';
import { CustomerDownPaymentDetailDialog } from './CustomerDownPaymentDetailDialog';
import { CustomerDownPaymentFormDialog } from './CustomerDownPaymentFormDialog';
import { CustomerDownPaymentReasonDialog } from './CustomerDownPaymentReasonDialog';
import { toastApiError } from './customer-down-payments-errors';
import {
    allowedDownPaymentActions,
    CUSTOMER_DOWN_PAYMENT_ENDPOINT,
    CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
    CUSTOMER_DOWN_PAYMENT_STATUSES,
    type CustomerDownPayment,
    type CustomerDownPaymentAllocation,
} from './customer-down-payments-helpers';
import { useCustomerDownPaymentMutations } from './useCustomerDownPaymentMutations';

// Kunci filter di UI -> parameter query API.
const LIST_PARAMS = {
    status: 'status',
    dpDateFrom: 'dp_date_from',
    dpDateTo: 'dp_date_to',
} as const;

const DATE_FILTERS: readonly FinanceDateFilter[] = [
    {
        key: 'dpDateFrom',
        labelKey: 'date_from',
        testIdSuffix: 'date-from',
        widthClass: 'w-[12rem]',
    },
    {
        key: 'dpDateTo',
        labelKey: 'date_to',
        testIdSuffix: 'date-to',
        widthClass: 'w-[12rem]',
    },
];

interface ReverseTarget {
    item: CustomerDownPayment;
    allocation: CustomerDownPaymentAllocation;
}

export default function CustomerDownPaymentsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const list = useFinanceList<CustomerDownPayment>({
        endpoint: CUSTOMER_DOWN_PAYMENT_ENDPOINT,
        queryKey: CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
        params: LIST_PARAMS,
    });
    const [formOpen, setFormOpen] = useState(false);
    const [editItem, setEditItem] = useState<CustomerDownPayment | null>(null);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [confirmItem, setConfirmItem] = useState<CustomerDownPayment | null>(
        null,
    );
    const [deleteItem, setDeleteItem] = useState<CustomerDownPayment | null>(
        null,
    );
    const [applyItem, setApplyItem] = useState<CustomerDownPayment | null>(
        null,
    );
    const [voidItem, setVoidItem] = useState<CustomerDownPayment | null>(null);
    const [reverseTarget, setReverseTarget] = useState<ReverseTarget | null>(
        null,
    );

    const canCreate = can('customer_down_payment.create');
    const canEdit = can('customer_down_payment.edit');
    const canDelete = can('customer_down_payment.delete');

    const mutations = useCustomerDownPaymentMutations();
    const columns = useMemo(() => createCustomerDownPaymentColumns(), []);

    const closeForm = () => {
        setFormOpen(false);
        setEditItem(null);
    };

    const openDetailAction = (action: () => void) => {
        setDetailUlid(null);
        action();
    };

    const renderRowActions = (item: CustomerDownPayment) => {
        const items = [
            <DropdownMenuItem
                key="view"
                onClick={() => setDetailUlid(item.ulid)}
            >
                {t('page.customer_down_payments.action.view')}
            </DropdownMenuItem>,
        ];
        const actions = allowedDownPaymentActions(
            item.status,
            { edit: canEdit, delete: canDelete },
            item.currency,
        );

        if (actions.includes('edit')) {
            items.push(
                <DropdownMenuItem
                    key="edit"
                    onClick={() => {
                        setEditItem(item);
                        setFormOpen(true);
                    }}
                >
                    {t('page.customer_down_payments.action.edit')}
                </DropdownMenuItem>,
            );
        }

        if (actions.includes('confirm')) {
            items.push(
                <DropdownMenuItem
                    key="confirm"
                    onClick={() => setConfirmItem(item)}
                >
                    {t('page.customer_down_payments.action.confirm')}
                </DropdownMenuItem>,
            );
        }

        if (actions.includes('apply')) {
            items.push(
                <DropdownMenuItem
                    key="apply"
                    onClick={() => setApplyItem(item)}
                >
                    {t('page.customer_down_payments.action.apply')}
                </DropdownMenuItem>,
            );
        }

        if (actions.includes('void')) {
            items.push(
                <DropdownMenuItem
                    key="void"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setVoidItem(item)}
                >
                    {t('page.customer_down_payments.action.void')}
                </DropdownMenuItem>,
            );
        }

        if (actions.includes('delete')) {
            items.push(
                <DropdownMenuItem
                    key="delete"
                    className="text-destructive-foreground focus:text-destructive-foreground"
                    onClick={() => setDeleteItem(item)}
                >
                    {t('page.customer_down_payments.action.delete')}
                </DropdownMenuItem>,
            );
        }

        return items;
    };

    const confirmConfig: StatusActionConfig<'confirm'> | undefined = confirmItem
        ? {
              action: 'confirm',
              label: t('page.customer_down_payments.action.confirm'),
              title: t('page.customer_down_payments.confirm.title'),
              description: t(
                  'page.customer_down_payments.confirm.description',
                  { number: confirmItem.dp_number ?? '' },
              ),
              confirmLabel: t('page.customer_down_payments.confirm.submit'),
          }
        : undefined;

    return (
        <>
            <FinanceListPage<CustomerDownPayment>
                i18nPrefix="page.customer_down_payments"
                testIdPrefix="customer-down-payments"
                breadcrumbHref="/customer-down-payments"
                breadcrumbGroupKey="menu.accounts_receivable"
                list={list}
                columns={columns}
                summary={null}
                statuses={CUSTOMER_DOWN_PAYMENT_STATUSES}
                dateFilters={DATE_FILTERS}
                showDirectionFilter={false}
                hideCreateWhenForbidden
                canCreate={canCreate}
                onCreate={() => {
                    setEditItem(null);
                    setFormOpen(true);
                }}
                getExtraActionItems={renderRowActions}
            />

            {formOpen ? (
                <CustomerDownPaymentFormDialog
                    key={editItem?.ulid ?? 'create'}
                    item={editItem}
                    isSaving={mutations.saveMutation.isPending}
                    onClose={closeForm}
                    onSubmit={async (payload) => {
                        await mutations.saveMutation.mutateAsync({
                            ulid: editItem?.ulid,
                            payload,
                        });
                    }}
                />
            ) : null}

            {applyItem ? (
                <CustomerDownPaymentApplyDialog
                    item={applyItem}
                    isSaving={mutations.applyMutation.isPending}
                    onClose={() => setApplyItem(null)}
                    onSubmit={async (payload) => {
                        await mutations.applyMutation.mutateAsync({
                            ulid: applyItem.ulid,
                            payload,
                        });
                    }}
                />
            ) : null}

            {voidItem ? (
                <CustomerDownPaymentReasonDialog
                    mode="void"
                    documentNumber={voidItem.dp_number ?? ''}
                    isSaving={mutations.voidMutation.isPending}
                    onClose={() => setVoidItem(null)}
                    onSubmit={async (payload) => {
                        await mutations.voidMutation.mutateAsync({
                            ulid: voidItem.ulid,
                            payload,
                        });
                    }}
                />
            ) : null}

            {reverseTarget ? (
                <CustomerDownPaymentReasonDialog
                    mode="reverse"
                    documentNumber={reverseTarget.item.dp_number ?? ''}
                    invoiceNumber={
                        reverseTarget.allocation.customer_invoice
                            ?.invoice_number ?? null
                    }
                    isSaving={mutations.reverseMutation.isPending}
                    onClose={() => setReverseTarget(null)}
                    onSubmit={async (payload) => {
                        await mutations.reverseMutation.mutateAsync({
                            ulid: reverseTarget.item.ulid,
                            allocationUlid: reverseTarget.allocation.ulid,
                            payload,
                        });
                    }}
                />
            ) : null}

            <CustomerDownPaymentDetailDialog
                ulid={detailUlid}
                canEdit={canEdit}
                canDelete={canDelete}
                onClose={() => setDetailUlid(null)}
                onEdit={(item) =>
                    openDetailAction(() => {
                        setEditItem(item);
                        setFormOpen(true);
                    })
                }
                onConfirm={(item) =>
                    openDetailAction(() => setConfirmItem(item))
                }
                onDelete={(item) => openDetailAction(() => setDeleteItem(item))}
                onApply={(item) => openDetailAction(() => setApplyItem(item))}
                onVoid={(item) => openDetailAction(() => setVoidItem(item))}
                onReverse={(item, allocation) =>
                    openDetailAction(() =>
                        setReverseTarget({ item, allocation }),
                    )
                }
            />

            <StatusActionDialog
                config={confirmConfig}
                processing={mutations.confirmMutation.isPending}
                processingLabel={t('common.saving')}
                onConfirm={() => {
                    if (!confirmItem) {
                        return;
                    }

                    mutations.confirmMutation.mutate(
                        { ulid: confirmItem.ulid },
                        {
                            onSuccess: () => setConfirmItem(null),
                            onError: (error) =>
                                toastApiError(
                                    error,
                                    t(
                                        'page.customer_down_payments.toast.confirm_failed',
                                    ),
                                ),
                        },
                    );
                }}
                onCancel={() => setConfirmItem(null)}
            />

            <DeleteConfirmationDialog<CustomerDownPayment>
                open={deleteItem !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleteItem(null);
                    }
                }}
                item={deleteItem}
                isLoading={mutations.deleteMutation.isPending}
                title={t('page.customer_down_payments.delete.title')}
                getDeleteMessage={(item) =>
                    t('page.customer_down_payments.delete.description', {
                        number: item.dp_number ?? '',
                    })
                }
                onConfirm={() => {
                    if (!deleteItem) {
                        return;
                    }

                    mutations.deleteMutation.mutate(
                        { ulid: deleteItem.ulid },
                        {
                            onSuccess: () => setDeleteItem(null),
                            onError: (error) =>
                                toastApiError(
                                    error,
                                    t(
                                        'page.customer_down_payments.toast.delete_failed',
                                    ),
                                ),
                        },
                    );
                }}
            />
        </>
    );
}
