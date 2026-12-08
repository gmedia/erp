'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDate } from '@/utils/formatters';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { TimesheetStatusBadge } from './TimesheetBadges';
import type { AllowedTimesheetActions } from './timesheet-actions';
import type { TimesheetItem } from './timesheet-types';

const fmt = (value: string) =>
    formatNumberByRegionalSettings(value, { minimumFractionDigits: 2 });

export function TimesheetDetailDialog({
    item,
    allowed,
    onClose,
    onSubmit,
    onApprove,
    onReject,
}: Readonly<{
    item: TimesheetItem | null;
    allowed: AllowedTimesheetActions | null;
    onClose: () => void;
    onSubmit: (item: TimesheetItem) => void;
    onApprove: (item: TimesheetItem) => void;
    onReject: (item: TimesheetItem) => void;
}>) {
    const { t } = useTranslation();

    const footer =
        item && allowed ? (
            <div className="flex flex-wrap gap-2">
                {allowed.submit ? (
                    <Button type="button" onClick={() => onSubmit(item)}>
                        {t('page.project_timesheets.action.submit')}
                    </Button>
                ) : null}
                {allowed.approve ? (
                    <Button type="button" onClick={() => onApprove(item)}>
                        {t('page.project_timesheets.action.approve')}
                    </Button>
                ) : null}
                {allowed.reject ? (
                    <Button
                        type="button"
                        variant="destructive"
                        onClick={() => onReject(item)}
                    >
                        {t('page.project_timesheets.action.reject')}
                    </Button>
                ) : null}
            </div>
        ) : undefined;

    return (
        <ViewModalShell
            open={item !== null}
            onClose={onClose}
            title={t('page.project_timesheets.detail_title')}
            description={item?.timesheet_number ?? ''}
            contentClassName="sm:max-w-2xl"
            footer={footer}
        >
            {item ? (
                <div className="grid gap-4" data-testid="timesheet-detail">
                    <div className="grid grid-cols-2 gap-3">
                        <ViewField
                            label={t('page.project_timesheets.column.employee')}
                            value={item.employee?.name}
                        />
                        <ViewField
                            label={t('page.project_timesheets.column.status')}
                            value={
                                <TimesheetStatusBadge status={item.status} />
                            }
                        />
                        <ViewField
                            label={t('page.project_timesheets.column.week')}
                            value={`${formatDate(item.week_start_date)} – ${formatDate(item.week_end_date)}`}
                        />
                        <ViewField
                            label={t(
                                'page.project_timesheets.column.total_hours',
                            )}
                            value={`${fmt(item.total_hours)} / ${fmt(item.total_billable_hours)}`}
                        />
                    </div>
                    {item.status === 'rejected' && item.rejection_reason ? (
                        <PageBanner
                            tone="warning"
                            title={t('page.project_timesheets.rejected_banner')}
                        >
                            {item.rejection_reason}
                        </PageBanner>
                    ) : null}
                    {item.attendance_warnings.length > 0 ? (
                        <div data-testid="timesheet-detail-warnings">
                            <PageBanner
                                tone="warning"
                                title={t(
                                    'page.project_timesheets.attendance.warning_title',
                                )}
                            >
                                <ul className="list-disc pl-4">
                                    {item.attendance_warnings.map((warning) => (
                                        <li key={warning.work_date}>
                                            {warning.message}
                                        </li>
                                    ))}
                                </ul>
                            </PageBanner>
                        </div>
                    ) : null}
                    <div className="grid gap-2">
                        {item.entries.map((entry) => (
                            <div
                                key={entry.id}
                                className="grid grid-cols-[auto_1fr_auto] items-start gap-3 rounded-md border p-2 text-sm"
                            >
                                <span className="whitespace-nowrap text-muted-foreground tabular-nums">
                                    {formatDate(entry.work_date)}
                                </span>
                                <span className="min-w-0">
                                    <span className="block truncate font-medium">
                                        {entry.project?.name ?? '-'}
                                    </span>
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {entry.task
                                            ? `${entry.task.code} · ${entry.task.name}`
                                            : t(
                                                  'page.project_timesheets.grid.no_task',
                                              )}
                                        {entry.is_billable
                                            ? ` · ${t('page.project_timesheets.grid.billable')}`
                                            : ''}
                                    </span>
                                </span>
                                <span className="font-medium whitespace-nowrap tabular-nums">
                                    {fmt(entry.hours)}
                                </span>
                            </div>
                        ))}
                    </div>
                    {item.notes ? (
                        <ViewField
                            label={t('page.project_timesheets.field.notes')}
                            value={item.notes}
                        />
                    ) : null}
                </div>
            ) : null}
        </ViewModalShell>
    );
}
