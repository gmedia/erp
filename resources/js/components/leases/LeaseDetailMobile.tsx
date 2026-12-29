import {
    initialOpenSchedule,
    journalBookVariant,
    journalStatusLabel,
    scheduleStatusVariant,
    ui,
    type LeaseSchedule,
    type LeaseScheduleJournal,
} from '@/components/leases/lease-display';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { ChevronDown } from 'lucide-react';

const SCHEDULE_AMOUNTS = [
    ['opening_liability', 'detail.opening_liability'],
    ['payment_amount', 'detail.payment'],
    ['interest_amount', 'detail.interest'],
    ['principal_reduction', 'detail.principal'],
    ['closing_liability', 'detail.closing_liability'],
    ['rou_depreciation_amount', 'detail.rou_depreciation'],
    ['closing_rou_nbv', 'detail.closing_rou_nbv'],
] as const;

export function LeaseScheduleMobileList({
    schedules,
    journals,
    currency,
    canPost,
    isPosting,
    onPost,
}: Readonly<{
    schedules: LeaseSchedule[];
    journals: LeaseScheduleJournal[];
    currency: string;
    canPost: boolean;
    isPosting: boolean;
    onPost: (schedule: LeaseSchedule) => void;
}>) {
    const { t } = useTranslation();
    const openUlid = initialOpenSchedule(schedules);

    return (
        <ul className="space-y-2" data-testid="lease-schedule-mobile">
            {schedules.map((schedule) => {
                const linkedJournals = journals.filter(
                    (journal) => journal.lease_schedule_id === schedule.id,
                );

                return (
                    <li
                        key={schedule.ulid}
                        className="min-w-0 rounded-xl bg-card"
                        data-testid="lease-schedule-item"
                    >
                        <Collapsible defaultOpen={schedule.ulid === openUlid}>
                            <CollapsibleTrigger className="group flex min-h-11 w-full items-center gap-2 rounded-xl p-3 text-left focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                                <span className="min-w-0 flex-1 space-y-0.5">
                                    <span className="block text-sm font-medium tabular-nums">
                                        {ui(t, 'detail.period')}{' '}
                                        {schedule.period_number}
                                    </span>
                                    <span className="block text-xs text-muted-foreground tabular-nums">
                                        {formatDate(schedule.due_date, {
                                            fallback: '—',
                                        })}{' '}
                                        · v{schedule.contract_version}
                                    </span>
                                </span>
                                <span className="shrink-0 space-y-1 text-right">
                                    <span className="block text-sm font-medium tabular-nums">
                                        {formatCurrency(
                                            schedule.payment_amount,
                                            { currency },
                                        )}
                                    </span>
                                    <Badge
                                        variant={scheduleStatusVariant(
                                            schedule.status,
                                        )}
                                    >
                                        {ui(
                                            t,
                                            `detail.schedule_status.${schedule.status}`,
                                        )}
                                    </Badge>
                                </span>
                                <ChevronDown
                                    aria-hidden="true"
                                    className="size-4 shrink-0 text-muted-foreground transition-transform group-data-[state=open]:rotate-180"
                                />
                            </CollapsibleTrigger>
                            <CollapsibleContent className="space-y-3 px-3 pb-3">
                                <dl className="space-y-1.5 text-sm">
                                    {SCHEDULE_AMOUNTS.map(([key, labelKey]) => (
                                        <div
                                            key={key}
                                            className="flex items-baseline justify-between gap-3"
                                        >
                                            <dt className="min-w-0 text-muted-foreground">
                                                {ui(t, labelKey)}
                                            </dt>
                                            <dd className="shrink-0 text-right tabular-nums">
                                                {formatCurrency(schedule[key], {
                                                    currency,
                                                })}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                <div className="flex flex-wrap gap-1">
                                    {linkedJournals.length > 0 ? (
                                        linkedJournals.map((journal) => (
                                            <Badge
                                                key={journal.id}
                                                variant={journalBookVariant(
                                                    journal.book_code,
                                                )}
                                            >
                                                {[
                                                    journal.book_code,
                                                    journal.journal_entry
                                                        ?.entry_number,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </Badge>
                                        ))
                                    ) : (
                                        <span className="text-xs text-muted-foreground">
                                            {ui(t, 'detail.no_journal')}
                                        </span>
                                    )}
                                </div>
                                {schedule.status === 'scheduled' ? (
                                    <Button
                                        type="button"
                                        className="min-h-11 w-full"
                                        disabled={!canPost || isPosting}
                                        onClick={() => onPost(schedule)}
                                        data-testid={`lease-post-schedule-${schedule.ulid}`}
                                    >
                                        {ui(
                                            t,
                                            isPosting
                                                ? 'action.posting'
                                                : 'action.post_accrual',
                                        )}
                                    </Button>
                                ) : null}
                            </CollapsibleContent>
                        </Collapsible>
                    </li>
                );
            })}
        </ul>
    );
}

export function LeaseJournalMobileList({
    journals,
    schedules,
}: Readonly<{
    journals: LeaseScheduleJournal[];
    schedules: LeaseSchedule[];
}>) {
    const { t } = useTranslation();

    return (
        <ul className="space-y-2" data-testid="lease-journals-mobile">
            {journals.map((journal) => {
                const period = schedules.find(
                    (schedule) => schedule.id === journal.lease_schedule_id,
                )?.period_number;

                return (
                    <li
                        key={journal.id}
                        className="min-w-0 space-y-1.5 rounded-xl bg-card p-3"
                        data-testid="lease-journal-item"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <p className="min-w-0 font-mono text-xs break-all">
                                {journal.journal_entry?.entry_number ?? '—'}
                            </p>
                            <Badge
                                variant={journalBookVariant(journal.book_code)}
                            >
                                {journal.book_code}
                            </Badge>
                        </div>
                        <p className="text-sm">
                            {ui(t, `detail.stage.${journal.posting_stage}`)}
                            {period
                                ? ` · ${ui(t, 'detail.period')} ${period}`
                                : ''}
                        </p>
                        <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                            <span className="tabular-nums">
                                {formatDate(journal.journal_entry?.entry_date, {
                                    fallback: '—',
                                })}
                            </span>
                            <span>
                                {journalStatusLabel(
                                    t,
                                    journal.journal_entry?.status,
                                )}
                            </span>
                        </div>
                    </li>
                );
            })}
        </ul>
    );
}
