'use client';

import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    FinanceDetailState,
    useFinanceDetail,
} from '@/components/finance/FinanceDetail';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { formatDate, formatDateTime, formatNumber } from '@/utils/formatters';
import { memo } from 'react';
import { Link } from 'react-router-dom';
import {
    CustomerDownPaymentAllocationStatusBadge,
    CustomerDownPaymentStatusBadge,
} from './CustomerDownPaymentBadges';
import { formatDownPaymentMoney } from './customer-down-payments-format';
import {
    allowedDownPaymentActions,
    canReverseAllocation,
    CUSTOMER_DOWN_PAYMENT_ENDPOINT,
    CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
    isForeignCurrency,
    type CustomerDownPayment,
    type CustomerDownPaymentAllocation,
    type CustomerDownPaymentJournalRef,
} from './customer-down-payments-helpers';

interface CustomerDownPaymentDetailDialogProps {
    ulid: string | null;
    canEdit: boolean;
    canDelete: boolean;
    onClose: () => void;
    onEdit: (item: CustomerDownPayment) => void;
    onConfirm: (item: CustomerDownPayment) => void;
    onDelete: (item: CustomerDownPayment) => void;
    onApply: (item: CustomerDownPayment) => void;
    onVoid: (item: CustomerDownPayment) => void;
    onReverse: (
        item: CustomerDownPayment,
        allocation: CustomerDownPaymentAllocation,
    ) => void;
}

function JournalLink({
    journal,
    canOpenJournal,
    missingLabel,
}: Readonly<{
    journal: CustomerDownPaymentJournalRef | null;
    canOpenJournal: boolean;
    missingLabel: string;
}>) {
    if (!journal) {
        return <span className="text-muted-foreground">{missingLabel}</span>;
    }

    const label = journal.entry_number ?? journal.ulid;

    if (!canOpenJournal || !journal.entry_number) {
        return <span>{label}</span>;
    }

    return (
        <Link
            to={`/journal-entries?search=${encodeURIComponent(journal.entry_number)}`}
            className="text-primary underline"
        >
            {label}
        </Link>
    );
}

export const CustomerDownPaymentDetailDialog = memo(
    function CustomerDownPaymentDetailDialog({
        ulid,
        canEdit,
        canDelete,
        onClose,
        onEdit,
        onConfirm,
        onDelete,
        onApply,
        onVoid,
        onReverse,
    }: Readonly<CustomerDownPaymentDetailDialogProps>) {
        const { t } = useTranslation();
        const { can } = usePermissions();
        const canOpenJournal = can('journal_entry');
        const canOpenInvoice = can('customer_invoice');
        const query = useFinanceDetail<CustomerDownPayment>(
            CUSTOMER_DOWN_PAYMENT_ENDPOINT,
            CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
            ulid,
        );

        if (ulid === null) {
            return null;
        }

        const item = query.data;
        const actions = item
            ? allowedDownPaymentActions(
                  item.status,
                  { edit: canEdit, delete: canDelete },
                  item.currency,
              )
            : [];

        return (
            <ViewModalShell
                open
                onClose={onClose}
                title={
                    item?.dp_number ?? t('page.customer_down_payments.title')
                }
                description={t(
                    'page.customer_down_payments.detail.description',
                )}
                contentClassName="sm:max-w-3xl"
                footer={
                    item ? (
                        <>
                            {actions.includes('edit') ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => onEdit(item)}
                                >
                                    {t(
                                        'page.customer_down_payments.action.edit',
                                    )}
                                </Button>
                            ) : null}
                            {actions.includes('confirm') ? (
                                <Button
                                    type="button"
                                    onClick={() => onConfirm(item)}
                                >
                                    {t(
                                        'page.customer_down_payments.action.confirm',
                                    )}
                                </Button>
                            ) : null}
                            {actions.includes('apply') ? (
                                <Button
                                    type="button"
                                    onClick={() => onApply(item)}
                                >
                                    {t(
                                        'page.customer_down_payments.action.apply',
                                    )}
                                </Button>
                            ) : null}
                            {actions.includes('void') ? (
                                <Button
                                    type="button"
                                    variant="destructive-soft"
                                    onClick={() => onVoid(item)}
                                >
                                    {t(
                                        'page.customer_down_payments.action.void',
                                    )}
                                </Button>
                            ) : null}
                            {actions.includes('delete') ? (
                                <Button
                                    type="button"
                                    variant="destructive-soft"
                                    onClick={() => onDelete(item)}
                                >
                                    {t(
                                        'page.customer_down_payments.action.delete',
                                    )}
                                </Button>
                            ) : null}
                        </>
                    ) : undefined
                }
            >
                <FinanceDetailState
                    query={query}
                    errorMessage={t('page.customer_down_payments.load_error')}
                >
                    {(detail) => {
                        const foreign = isForeignCurrency(detail.currency);
                        const showForeignNotice =
                            foreign &&
                            (detail.status === 'confirmed' ||
                                detail.status === 'partially_applied');
                        const allocations = detail.allocations ?? [];

                        return (
                            <div className="space-y-4">
                                <div className="grid gap-3 py-1 sm:grid-cols-2">
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.status',
                                        )}
                                        value={
                                            <CustomerDownPaymentStatusBadge
                                                status={detail.status}
                                            />
                                        }
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.customer',
                                        )}
                                        value={detail.customer?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.branch',
                                        )}
                                        value={detail.branch?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.fiscal_year',
                                        )}
                                        value={detail.fiscal_year?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.dp_date',
                                        )}
                                        value={formatDate(detail.dp_date, {
                                            fallback: '—',
                                        })}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.payment_method',
                                        )}
                                        value={t(
                                            `page.customer_down_payments.payment_method.${detail.payment_method}`,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.bank_account',
                                        )}
                                        value={
                                            detail.bank_account
                                                ? `${detail.bank_account.code} — ${detail.bank_account.name}`
                                                : '—'
                                        }
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.currency',
                                        )}
                                        value={detail.currency}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.exchange_rate',
                                        )}
                                        value={formatNumber(
                                            detail.exchange_rate,
                                            {
                                                minimumFractionDigits: 0,
                                                maximumFractionDigits: 6,
                                            },
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.amount,
                                            detail.currency,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.tax_group',
                                        )}
                                        value={
                                            detail.tax_group
                                                ? `${detail.tax_group.code} — ${detail.tax_group.name}`
                                                : '—'
                                        }
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.tax_amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.tax_amount,
                                            detail.currency,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.total_amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.total_amount,
                                            detail.currency,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.applied_amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.applied_amount,
                                            detail.currency,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.remaining_amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.remaining_amount,
                                            detail.currency,
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.base_amount',
                                        )}
                                        value={formatDownPaymentMoney(
                                            detail.base_amount,
                                            'IDR',
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.reference',
                                        )}
                                        value={detail.reference ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.journal_entry',
                                        )}
                                        value={
                                            <JournalLink
                                                journal={detail.journal_entry}
                                                canOpenJournal={canOpenJournal}
                                                missingLabel={t(
                                                    'page.customer_down_payments.detail.no_journal',
                                                )}
                                            />
                                        }
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.created_by',
                                        )}
                                        value={detail.created_by?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.created_at',
                                        )}
                                        value={formatDateTime(
                                            detail.created_at,
                                            { fallback: '—' },
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.confirmed_by',
                                        )}
                                        value={detail.confirmed_by?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.confirmed_at',
                                        )}
                                        value={formatDateTime(
                                            detail.confirmed_at,
                                            { fallback: '—' },
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.voided_by',
                                        )}
                                        value={detail.voided_by?.name ?? '—'}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.voided_at',
                                        )}
                                        value={formatDateTime(
                                            detail.voided_at,
                                            { fallback: '—' },
                                        )}
                                    />
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.void_reason',
                                        )}
                                        value={detail.void_reason ?? '—'}
                                    />
                                </div>

                                {detail.notes ? (
                                    <ViewField
                                        label={t(
                                            'page.customer_down_payments.detail.notes',
                                        )}
                                        value={detail.notes}
                                    />
                                ) : null}

                                {showForeignNotice ? (
                                    <p
                                        role="note"
                                        className="rounded-md bg-warning-soft px-3 py-2 text-sm text-warning"
                                    >
                                        {t(
                                            'customer_down_payment.foreign_currency_not_supported',
                                        )}
                                    </p>
                                ) : null}

                                <div className="space-y-2">
                                    <div className="text-xs font-medium text-muted-foreground">
                                        {t(
                                            'page.customer_down_payments.detail.allocations_title',
                                        )}
                                    </div>
                                    {allocations.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'page.customer_down_payments.detail.no_allocations',
                                            )}
                                        </p>
                                    ) : (
                                        <div className="space-y-2">
                                            {allocations.map((allocation) => {
                                                const invoiceNumber =
                                                    allocation.customer_invoice
                                                        ?.invoice_number ??
                                                    null;
                                                const canReverse =
                                                    canReverseAllocation(
                                                        allocation.status,
                                                        canEdit,
                                                    );

                                                return (
                                                    <div
                                                        key={allocation.id}
                                                        className="space-y-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                                                    >
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <div className="min-w-0">
                                                                <div className="truncate font-medium">
                                                                    {invoiceNumber &&
                                                                    canOpenInvoice ? (
                                                                        <Link
                                                                            to={`/customer-invoices?search=${encodeURIComponent(invoiceNumber)}`}
                                                                            className="text-primary underline"
                                                                        >
                                                                            {
                                                                                invoiceNumber
                                                                            }
                                                                        </Link>
                                                                    ) : (
                                                                        (invoiceNumber ??
                                                                        '—')
                                                                    )}
                                                                </div>
                                                                <div className="text-xs text-muted-foreground">
                                                                    {formatDate(
                                                                        allocation.application_date,
                                                                        {
                                                                            fallback:
                                                                                '—',
                                                                        },
                                                                    )}
                                                                </div>
                                                            </div>
                                                            <div className="flex items-center gap-2">
                                                                <CustomerDownPaymentAllocationStatusBadge
                                                                    status={
                                                                        allocation.status
                                                                    }
                                                                />
                                                                <span className="text-right font-medium whitespace-nowrap tabular-nums">
                                                                    {formatDownPaymentMoney(
                                                                        allocation.amount,
                                                                        detail.currency,
                                                                    )}
                                                                </span>
                                                            </div>
                                                        </div>

                                                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                                            <span>
                                                                {t(
                                                                    'page.customer_down_payments.detail.allocation_journal',
                                                                )}
                                                                :{' '}
                                                                <JournalLink
                                                                    journal={
                                                                        allocation.journal_entry
                                                                    }
                                                                    canOpenJournal={
                                                                        canOpenJournal
                                                                    }
                                                                    missingLabel={t(
                                                                        'page.customer_down_payments.detail.no_journal',
                                                                    )}
                                                                />
                                                            </span>
                                                            {canReverse ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        onReverse(
                                                                            detail,
                                                                            allocation,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'page.customer_down_payments.action.reverse',
                                                                    )}
                                                                </Button>
                                                            ) : null}
                                                        </div>

                                                        {allocation.notes ? (
                                                            <p className="text-xs text-muted-foreground">
                                                                {
                                                                    allocation.notes
                                                                }
                                                            </p>
                                                        ) : null}

                                                        {allocation.status ===
                                                        'reversed' ? (
                                                            <div className="space-y-1 border-t border-border pt-2 text-xs text-muted-foreground">
                                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                                    <span>
                                                                        {t(
                                                                            'page.customer_down_payments.detail.reversed_on',
                                                                            {
                                                                                date: formatDate(
                                                                                    allocation.reversal_date,
                                                                                    {
                                                                                        fallback:
                                                                                            '—',
                                                                                    },
                                                                                ),
                                                                            },
                                                                        )}
                                                                    </span>
                                                                    <span>
                                                                        {t(
                                                                            'page.customer_down_payments.detail.allocation_journal',
                                                                        )}
                                                                        :{' '}
                                                                        <JournalLink
                                                                            journal={
                                                                                allocation.reversal_journal_entry
                                                                            }
                                                                            canOpenJournal={
                                                                                canOpenJournal
                                                                            }
                                                                            missingLabel={t(
                                                                                'page.customer_down_payments.detail.no_journal',
                                                                            )}
                                                                        />
                                                                    </span>
                                                                </div>
                                                                {allocation.reversal_reason ? (
                                                                    <p>
                                                                        {t(
                                                                            'page.customer_down_payments.detail.reversal_reason',
                                                                        )}
                                                                        :{' '}
                                                                        {
                                                                            allocation.reversal_reason
                                                                        }
                                                                    </p>
                                                                ) : null}
                                                                {allocation
                                                                    .reversed_by
                                                                    ?.name ? (
                                                                    <p>
                                                                        {t(
                                                                            'page.customer_down_payments.detail.reversed_by',
                                                                        )}
                                                                        :{' '}
                                                                        {
                                                                            allocation
                                                                                .reversed_by
                                                                                .name
                                                                        }
                                                                    </p>
                                                                ) : null}
                                                            </div>
                                                        ) : null}
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    )}
                                </div>

                                {detail.status === 'void' &&
                                detail.voided_at ? (
                                    <div className="flex flex-wrap gap-2 text-xs text-muted-foreground">
                                        <Badge variant="outline">
                                            {t(
                                                'page.customer_down_payments.status.void',
                                            )}
                                        </Badge>
                                        <span>
                                            {t(
                                                'page.customer_down_payments.detail.voided_on',
                                                {
                                                    date: formatDateTime(
                                                        detail.voided_at,
                                                        { fallback: '—' },
                                                    ),
                                                },
                                            )}
                                        </span>
                                    </div>
                                ) : null}
                            </div>
                        );
                    }}
                </FinanceDetailState>
            </ViewModalShell>
        );
    },
);
