'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { PageBanner } from '@/components/common/PageBanner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { formatDate } from '@/lib/utils';
import { toDateInputValue } from '@/utils/date-format';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ProjectMoney } from './ProjectMoney';
import {
    PROJECTS_ENDPOINT,
    PROJECTS_QUERY_KEY,
    useContractPosition,
    useRevenueRecognitions,
} from './project-api';
import { extractApiErrorMessage } from './project-mutations';
import type { ProjectItem, RevenueRecognitionItem } from './project-types';

const TODAY = () => toDateInputValue(new Date());
const DECIMAL = /^\d{1,16}(\.\d{1,2})?$/;

function percent(value: string): string {
    return `${formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}%`;
}

function Metric({
    label,
    children,
    testId,
}: Readonly<{ label: string; children: React.ReactNode; testId?: string }>) {
    return (
        <div className="space-y-0.5" data-testid={testId}>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="text-sm font-medium tabular-nums">{children}</dd>
        </div>
    );
}

function JournalLink({ item }: Readonly<{ item: RevenueRecognitionItem }>) {
    if (!item.journal_entry) {
        return <span>-</span>;
    }

    return (
        <Link
            to={`/journal-entries?search=${encodeURIComponent(item.journal_entry.entry_number)}`}
            className="text-primary hover:underline"
            data-testid="recognition-journal-link"
        >
            {item.journal_entry.entry_number}
        </Link>
    );
}

/**
 * Drawer pengakuan pendapatan PSAK 115 (cost-to-cost): menampilkan posisi kontrak, mengakui pendapatan periode
 * (POST) lalu memuat riwayat. Jurnal diposting backend (Dr 21310 maks. saldo + Dr 11410 / Cr 41300).
 */
export function ProjectRevenueDrawer({
    project,
    canRecognize,
    open,
    onOpenChange,
}: Readonly<{
    project: ProjectItem;
    canRecognize: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const currency = project.currency?.code;
    const history = useRevenueRecognitions(project.ulid, open);
    const position = useContractPosition(project.ulid, open);
    const [date, setDate] = useState(TODAY());
    const [estimate, setEstimate] = useState('');
    const [notes, setNotes] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [recognized, setRecognized] = useState<RevenueRecognitionItem | null>(
        null,
    );

    const rows = history.data ?? [];
    const latest = rows[0] ?? null;

    useEffect(() => {
        if (open) {
            setDate(TODAY());
            setEstimate('');
            setNotes('');
            setError(null);
            setRecognized(null);
        }
    }, [open]);

    const estimateInvalid =
        estimate.trim() !== '' && !DECIMAL.test(estimate.trim());
    const effectiveEstimate =
        estimate.trim() === '' ? project.budget_amount : estimate.trim();

    const submit = async () => {
        setSubmitting(true);
        setError(null);
        try {
            const response = await axios.post<{ data: RevenueRecognitionItem }>(
                `${PROJECTS_ENDPOINT}/${project.ulid}/revenue-recognitions`,
                {
                    recognition_date: date,
                    ...(estimate.trim() === ''
                        ? {}
                        : { estimated_total_cost: estimate.trim() }),
                    ...(notes.trim() === '' ? {} : { notes: notes.trim() }),
                },
            );
            setRecognized(response.data.data);
            await queryClient.invalidateQueries({
                queryKey: [...PROJECTS_QUERY_KEY],
            });
        } catch (caught: unknown) {
            setError(
                extractApiErrorMessage(caught) ??
                    t('page.projects.recognition.failed'),
            );
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                className="flex w-full flex-col gap-0 sm:max-w-2xl"
                data-testid="project-revenue-drawer"
            >
                <SheetHeader>
                    <SheetTitle>
                        {t('page.projects.recognition.title')}
                    </SheetTitle>
                    <SheetDescription>
                        {t('page.projects.recognition.description')}
                    </SheetDescription>
                </SheetHeader>

                <div className="min-h-0 flex-1 space-y-5 overflow-y-auto px-4 pb-4">
                    {error ? (
                        <PageBanner
                            tone="destructive"
                            title={t('page.projects.recognition.error_title')}
                        >
                            {error}
                        </PageBanner>
                    ) : null}
                    {history.isError || position.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t(
                                'page.projects.recognition.load_error_title',
                            )}
                        >
                            <span data-testid="recognition-load-error">
                                {t('page.projects.recognition.load_error')}
                            </span>
                        </PageBanner>
                    ) : null}

                    <dl
                        className="grid grid-cols-2 gap-3 rounded-lg border border-border bg-card p-3"
                        data-testid="recognition-position"
                    >
                        <Metric
                            label={t(
                                'page.projects.recognition.estimated_cost',
                            )}
                            testId="recognition-estimated-cost"
                        >
                            <ProjectMoney
                                value={
                                    recognized?.estimated_total_cost ??
                                    latest?.estimated_total_cost ??
                                    effectiveEstimate
                                }
                                currency={currency}
                            />
                        </Metric>
                        <Metric
                            label={t('page.projects.recognition.actual_cost')}
                            testId="recognition-actual-cost"
                        >
                            {recognized || latest ? (
                                <ProjectMoney
                                    value={
                                        (recognized ?? latest)!
                                            .actual_cost_to_date
                                    }
                                    currency={currency}
                                />
                            ) : (
                                '-'
                            )}
                        </Metric>
                        <Metric
                            label={t('page.projects.recognition.completion')}
                            testId="recognition-completion"
                        >
                            {recognized || latest
                                ? percent(
                                      (recognized ?? latest)!
                                          .completion_percentage,
                                  )
                                : '-'}
                        </Metric>
                        <Metric
                            label={t('page.projects.recognition.cumulative')}
                            testId="recognition-cumulative"
                        >
                            <ProjectMoney
                                value={
                                    position.data
                                        ?.cumulative_recognized_revenue ??
                                    '0.00'
                                }
                                currency={currency}
                            />
                        </Metric>
                        <Metric
                            label={t('page.projects.recognition.period')}
                            testId="recognition-period"
                        >
                            {recognized || latest ? (
                                <ProjectMoney
                                    value={
                                        (recognized ?? latest)!
                                            .period_recognized_revenue
                                    }
                                    currency={currency}
                                />
                            ) : (
                                '-'
                            )}
                        </Metric>
                        <Metric
                            label={t('page.projects.recognition.billed')}
                            testId="recognition-billed"
                        >
                            <ProjectMoney
                                value={
                                    position.data?.cumulative_billed ?? '0.00'
                                }
                                currency={currency}
                            />
                        </Metric>
                        <Metric label={t('page.projects.recognition.unbilled')}>
                            <ProjectMoney
                                value={
                                    position.data?.unbilled_revenue ?? '0.00'
                                }
                                currency={currency}
                            />
                        </Metric>
                        <Metric label={t('page.projects.recognition.deferred')}>
                            <ProjectMoney
                                value={
                                    position.data?.deferred_revenue ?? '0.00'
                                }
                                currency={currency}
                            />
                        </Metric>
                    </dl>

                    {recognized ? (
                        <div
                            role="status"
                            data-testid="recognition-result"
                            className="space-y-1 rounded-lg border border-border bg-muted/40 p-3 text-sm"
                        >
                            <p className="font-medium">
                                {t('page.projects.recognition.created')}
                            </p>
                            <p>
                                {t('page.projects.recognition.journal')}:{' '}
                                <JournalLink item={recognized} />
                            </p>
                        </div>
                    ) : null}

                    {canRecognize ? (
                        <section
                            className="space-y-3"
                            aria-label={t(
                                'page.projects.recognition.form_title',
                            )}
                        >
                            <h3 className="text-sm font-semibold">
                                {t('page.projects.recognition.form_title')}
                            </h3>
                            <div className="grid gap-3 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label>
                                        {t('page.projects.recognition.date')}
                                    </Label>
                                    <FilterDatePicker
                                        value={date}
                                        placeholder={t(
                                            'page.projects.recognition.date',
                                        )}
                                        onChange={(event) =>
                                            setDate(event.target.value)
                                        }
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="recognition-estimate">
                                        {t(
                                            'page.projects.recognition.estimate_input',
                                        )}
                                    </Label>
                                    <Input
                                        id="recognition-estimate"
                                        inputMode="decimal"
                                        value={estimate}
                                        aria-invalid={estimateInvalid}
                                        placeholder={project.budget_amount}
                                        onChange={(event) =>
                                            setEstimate(event.target.value)
                                        }
                                    />
                                    {estimateInvalid ? (
                                        <p className="text-xs text-destructive-foreground">
                                            {t(
                                                'validation.projects.amount_invalid',
                                            )}
                                        </p>
                                    ) : null}
                                </div>
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="recognition-notes">
                                    {t('page.projects.recognition.notes')}
                                </Label>
                                <Input
                                    id="recognition-notes"
                                    value={notes}
                                    maxLength={2000}
                                    onChange={(event) =>
                                        setNotes(event.target.value)
                                    }
                                />
                            </div>
                            <Button
                                type="button"
                                disabled={
                                    submitting || estimateInvalid || date === ''
                                }
                                onClick={() => void submit()}
                                data-testid="recognition-submit"
                            >
                                {submitting
                                    ? t('common.saving')
                                    : t('page.projects.recognition.submit')}
                            </Button>
                        </section>
                    ) : null}

                    <section
                        className="space-y-2"
                        data-testid="recognition-history"
                    >
                        <h3 className="text-sm font-semibold">
                            {t('page.projects.recognition.history')}
                        </h3>
                        {history.isError ? null : rows.length === 0 ? (
                            <p className="py-4 text-center text-sm text-muted-foreground">
                                {t('page.projects.recognition.history_empty')}
                            </p>
                        ) : (
                            <>
                                <div className="max-md:hidden">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'page.projects.recognition.col_period',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'page.projects.recognition.completion',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'page.projects.recognition.period',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'page.projects.recognition.journal',
                                                    )}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((item) => (
                                                <TableRow
                                                    key={item.id}
                                                    data-testid="recognition-row"
                                                >
                                                    <TableCell>
                                                        {formatDate(
                                                            item.recognition_date,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {percent(
                                                            item.completion_percentage,
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <ProjectMoney
                                                            value={
                                                                item.period_recognized_revenue
                                                            }
                                                            currency={currency}
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <JournalLink
                                                            item={item}
                                                        />
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                                <ul className="space-y-2 md:hidden">
                                    {rows.map((item) => (
                                        <li
                                            key={item.id}
                                            data-testid="recognition-card"
                                            className="space-y-1 rounded-lg border border-border bg-card p-3 text-sm"
                                        >
                                            <div className="flex justify-between gap-2">
                                                <span>
                                                    {formatDate(
                                                        item.recognition_date,
                                                    )}
                                                </span>
                                                <span className="tabular-nums">
                                                    {percent(
                                                        item.completion_percentage,
                                                    )}
                                                </span>
                                            </div>
                                            <ProjectMoney
                                                value={
                                                    item.period_recognized_revenue
                                                }
                                                currency={currency}
                                            />
                                            <div>
                                                <JournalLink item={item} />
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                    </section>
                </div>
            </SheetContent>
        </Sheet>
    );
}
