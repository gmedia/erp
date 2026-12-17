'use client';

import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    FinanceDetailState,
    useFinanceDetail,
} from '@/components/finance/FinanceDetail';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    FORMAT_LOCALE,
    formatCurrency,
    formatDate,
    formatDateTime,
} from '@/utils/formatters';
import { translateOr } from '@/utils/i18nFallback';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { memo } from 'react';
import { Link } from 'react-router-dom';
import {
    PostDatedCheckDirectionBadge,
    PostDatedCheckStatusBadge,
} from './PostDatedCheckBadges';
import {
    POST_DATED_CHECK_ENDPOINT,
    POST_DATED_CHECK_QUERY_KEY,
    postDatedCheckCounterparty,
    type PostDatedCheck,
} from './post-dated-checks-helpers';

export const PostDatedCheckDetailDialog = memo(
    function PostDatedCheckDetailDialog({
        ulid,
        onClose,
    }: Readonly<{
        ulid: string | null;
        onClose: () => void;
    }>) {
        const { t } = useTranslation();
        const { can } = usePermissions();
        const canOpenJournal = can('journal_entry');
        const query = useFinanceDetail<PostDatedCheck>(
            POST_DATED_CHECK_ENDPOINT,
            POST_DATED_CHECK_QUERY_KEY,
            ulid,
        );

        if (ulid === null) {
            return null;
        }

        return (
            <ViewModalShell
                open
                onClose={onClose}
                title={
                    query.data?.document_number ??
                    t('page.post_dated_checks.title')
                }
                description={t('page.post_dated_checks.detail.description')}
                contentClassName="sm:max-w-3xl"
            >
                <FinanceDetailState
                    query={query}
                    errorMessage={t('page.post_dated_checks.load_error')}
                >
                    {(item) => (
                        <div className="space-y-4">
                            <div className="grid gap-3 py-1 sm:grid-cols-2">
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.company',
                                    )}
                                    value={item.company?.name ?? '—'}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.branch',
                                    )}
                                    value={item.branch?.name ?? '—'}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.counterparty',
                                    )}
                                    value={postDatedCheckCounterparty(item)}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.direction',
                                    )}
                                    value={
                                        <PostDatedCheckDirectionBadge
                                            direction={item.direction}
                                        />
                                    }
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.status',
                                    )}
                                    value={
                                        <PostDatedCheckStatusBadge
                                            status={item.status}
                                        />
                                    }
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.check_number',
                                    )}
                                    value={item.check_number}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.issuer_bank',
                                    )}
                                    value={item.issuer_bank_name}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.issue_date',
                                    )}
                                    value={formatDate(item.issue_date, {
                                        fallback: '—',
                                    })}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.maturity_date',
                                    )}
                                    value={formatDate(item.maturity_date, {
                                        fallback: '—',
                                    })}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.currency',
                                    )}
                                    value={item.currency_code}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.exchange_rate',
                                    )}
                                    value={item.exchange_rate}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.amount',
                                    )}
                                    value={formatCurrencyByRegionalSettings(
                                        item.amount,
                                        {
                                            locale: FORMAT_LOCALE,
                                            currency: item.currency_code,
                                            minimumFractionDigits: 0,
                                            maximumFractionDigits: 2,
                                        },
                                    )}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.base_amount',
                                    )}
                                    value={formatCurrency(item.base_amount)}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.bank_account',
                                    )}
                                    value={
                                        item.bank_account
                                            ? `${item.bank_account.code} — ${item.bank_account.name}`
                                            : '—'
                                    }
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.deposited_at',
                                    )}
                                    value={formatDate(item.deposited_at, {
                                        fallback: '—',
                                    })}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.cleared_date',
                                    )}
                                    value={formatDate(item.cleared_date, {
                                        fallback: '—',
                                    })}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.bounced_date',
                                    )}
                                    value={formatDate(item.bounced_date, {
                                        fallback: '—',
                                    })}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.bounce_reason',
                                    )}
                                    value={item.bounce_reason ?? '—'}
                                />
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.created_at',
                                    )}
                                    value={formatDateTime(item.created_at, {
                                        fallback: '—',
                                    })}
                                />
                            </div>

                            {item.notes ? (
                                <ViewField
                                    label={t(
                                        'page.post_dated_checks.detail.notes',
                                    )}
                                    value={item.notes}
                                />
                            ) : null}

                            <div className="space-y-2">
                                <div className="text-xs font-medium text-muted-foreground">
                                    {t(
                                        'page.post_dated_checks.detail.allocations_title',
                                    )}
                                </div>
                                {item.allocations.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'page.post_dated_checks.detail.no_allocations',
                                        )}
                                    </p>
                                ) : (
                                    <div className="space-y-1">
                                        {item.allocations.map((allocation) => (
                                            <div
                                                key={allocation.id}
                                                className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                                            >
                                                <span className="truncate font-medium">
                                                    {allocation.document_number ??
                                                        '—'}
                                                </span>
                                                <span className="flex items-center gap-3">
                                                    <span className="text-right tabular-nums">
                                                        {formatCurrencyByRegionalSettings(
                                                            allocation.allocated_amount,
                                                            {
                                                                locale: FORMAT_LOCALE,
                                                                currency:
                                                                    item.currency_code,
                                                                minimumFractionDigits: 0,
                                                                maximumFractionDigits: 2,
                                                            },
                                                        )}
                                                    </span>
                                                    <span className="text-right text-xs text-muted-foreground tabular-nums">
                                                        {formatCurrency(
                                                            allocation.allocated_base_amount,
                                                        )}
                                                    </span>
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            <div className="space-y-2">
                                <div className="text-xs font-medium text-muted-foreground">
                                    {t(
                                        'page.post_dated_checks.detail.journals_title',
                                    )}
                                </div>
                                {item.journals.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'page.post_dated_checks.detail.journal_missing',
                                        )}
                                    </p>
                                ) : (
                                    <div className="space-y-1">
                                        {item.journals.map((journal) => (
                                            <div
                                                key={journal.id}
                                                className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                                            >
                                                <span className="flex items-center gap-2">
                                                    <Badge variant="outline">
                                                        {translateOr(
                                                            t,
                                                            `page.post_dated_checks.stage.${journal.stage}`,
                                                            journal.stage,
                                                        )}
                                                    </Badge>
                                                    <span className="text-xs text-muted-foreground">
                                                        {journal.book_code}
                                                    </span>
                                                </span>
                                                <span className="text-right text-sm">
                                                    {journal.entry_number ? (
                                                        canOpenJournal ? (
                                                            <Link
                                                                to={`/journal-entries?search=${encodeURIComponent(journal.entry_number)}`}
                                                                className="text-primary underline"
                                                            >
                                                                {
                                                                    journal.entry_number
                                                                }
                                                            </Link>
                                                        ) : (
                                                            journal.entry_number
                                                        )
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            {t(
                                                                'page.post_dated_checks.detail.journal_missing',
                                                            )}
                                                        </span>
                                                    )}
                                                </span>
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
    },
);
