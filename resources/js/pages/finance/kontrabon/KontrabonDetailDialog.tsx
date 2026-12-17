'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    FinanceDetailState,
    useFinanceDetail,
} from '@/components/finance/FinanceDetail';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency, formatDate, formatDateTime } from '@/utils/formatters';
import { memo } from 'react';
import {
    KontrabonDirectionBadge,
    KontrabonStatusBadge,
} from './KontrabonBadges';
import {
    KONTRABON_ENDPOINT,
    KONTRABON_QUERY_KEY,
    kontrabonCounterparty,
    kontrabonDocumentDate,
    type Kontrabon,
} from './kontrabon-helpers';

export const KontrabonDetailDialog = memo(function KontrabonDetailDialog({
    ulid,
    onClose,
}: Readonly<{
    ulid: string | null;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const query = useFinanceDetail<Kontrabon>(
        KONTRABON_ENDPOINT,
        KONTRABON_QUERY_KEY,
        ulid,
    );

    if (ulid === null) {
        return null;
    }

    return (
        <ViewModalShell
            open
            onClose={onClose}
            title={query.data?.kontrabon_number ?? t('page.kontrabon.title')}
            description={t('page.kontrabon.detail.description')}
            contentClassName="sm:max-w-2xl"
        >
            <FinanceDetailState
                query={query}
                errorMessage={t('page.kontrabon.load_error')}
            >
                {(item) => (
                    <div className="space-y-4">
                        <div className="grid gap-3 py-1 sm:grid-cols-2">
                            <ViewField
                                label={t('page.kontrabon.detail.company')}
                                value={item.company?.name ?? '—'}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.branch')}
                                value={item.branch?.name ?? '—'}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.counterparty')}
                                value={kontrabonCounterparty(item)}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.direction')}
                                value={
                                    <KontrabonDirectionBadge
                                        direction={item.type}
                                    />
                                }
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.status')}
                                value={
                                    <KontrabonStatusBadge
                                        status={item.status}
                                    />
                                }
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.document_date')}
                                value={formatDate(kontrabonDocumentDate(item), {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.receipt_date')}
                                value={formatDate(item.receipt_date, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t(
                                    'page.kontrabon.detail.agreed_due_date',
                                )}
                                value={formatDate(item.agreed_due_date, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t(
                                    'page.kontrabon.detail.recipient_name',
                                )}
                                value={item.recipient_name ?? '—'}
                            />
                            <ViewField
                                label={t(
                                    'page.kontrabon.detail.reference_number',
                                )}
                                value={item.reference_number ?? '—'}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.created_at')}
                                value={formatDateTime(item.created_at, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t(
                                    'page.kontrabon.detail.acknowledged_at',
                                )}
                                value={formatDateTime(item.acknowledged_at, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.completed_at')}
                                value={formatDateTime(item.completed_at, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t('page.kontrabon.detail.cancelled_at')}
                                value={formatDateTime(item.cancelled_at, {
                                    fallback: '—',
                                })}
                            />
                        </div>

                        {item.notes ? (
                            <ViewField
                                label={t('page.kontrabon.detail.notes')}
                                value={item.notes}
                            />
                        ) : null}

                        <div className="space-y-2">
                            <div className="text-xs font-medium text-muted-foreground">
                                {t('page.kontrabon.detail.items_title')}
                            </div>
                            {item.items.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('page.kontrabon.detail.no_items')}
                                </p>
                            ) : (
                                <div className="space-y-1">
                                    {item.items.map((document) => (
                                        <div
                                            key={document.id}
                                            className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                                        >
                                            <div className="min-w-0">
                                                <div className="truncate font-medium">
                                                    {document.document_number ??
                                                        '—'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {t(
                                                        'page.kontrabon.detail.item_due_date',
                                                    )}
                                                    :{' '}
                                                    {formatDate(
                                                        document.due_date,
                                                        {
                                                            fallback: '—',
                                                        },
                                                    )}
                                                    {document.original_due_date &&
                                                    document.original_due_date !==
                                                        document.due_date ? (
                                                        <>
                                                            {' · '}
                                                            {t(
                                                                'page.kontrabon.detail.item_original_due_date',
                                                            )}
                                                            :{' '}
                                                            {formatDate(
                                                                document.original_due_date,
                                                                {
                                                                    fallback:
                                                                        '—',
                                                                },
                                                            )}
                                                        </>
                                                    ) : null}
                                                </div>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <Badge variant="outline">
                                                    {document.document_type ===
                                                    'supplier_bill'
                                                        ? t(
                                                              'page.kontrabon.direction.payable',
                                                          )
                                                        : t(
                                                              'page.kontrabon.direction.receivable',
                                                          )}
                                                </Badge>
                                                {document.status ? (
                                                    <StatusBadgeLabel
                                                        status={document.status}
                                                    />
                                                ) : null}
                                                <span className="text-right font-medium whitespace-nowrap tabular-nums">
                                                    {formatCurrency(
                                                        document.amount_due,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}
            </FinanceDetailState>
        </ViewModalShell>
    );
});
