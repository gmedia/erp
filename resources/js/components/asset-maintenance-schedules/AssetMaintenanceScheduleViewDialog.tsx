'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTranslation } from '@/contexts/i18n-context';
import { FORMAT_LOCALE, formatDate } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { Link } from 'react-router-dom';
import { ScheduleStatusBadge } from './AssetMaintenanceScheduleColumns';
import { isScheduleDue, type AssetMaintenanceSchedule } from './types';

function DetailRow({
    label,
    children,
}: Readonly<{ label: string; children: React.ReactNode }>) {
    return (
        <div className="grid grid-cols-1 gap-1 border-b border-border py-2 sm:grid-cols-3">
            <span className="text-xs font-medium text-muted-foreground">
                {label}
            </span>
            <div className="text-sm text-foreground sm:col-span-2">
                {children}
            </div>
        </div>
    );
}

export function AssetMaintenanceScheduleViewDialog({
    schedule,
    canEdit,
    isGenerating,
    onClose,
    onEdit,
    onGenerate,
}: Readonly<{
    schedule: AssetMaintenanceSchedule;
    canEdit: boolean;
    isGenerating: boolean;
    onClose: () => void;
    onEdit: () => void;
    onGenerate: () => void;
}>) {
    const { t } = useTranslation();

    const frequencyLabel =
        schedule.frequency === 'custom_days' && schedule.interval_days
            ? t(
                  'asset_maintenance_schedule.frequency.custom_days_value',
              ).replace('{days}', String(schedule.interval_days))
            : t(`asset_maintenance_schedule.frequency.${schedule.frequency}`);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle className="flex flex-wrap items-center gap-2">
                        <span>{schedule.title}</span>
                        <ScheduleStatusBadge schedule={schedule} />
                    </DialogTitle>
                    <DialogDescription>
                        {t('asset_maintenance_schedule.detail.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-0.5">
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.asset')}
                    >
                        {schedule.asset ? (
                            <Link
                                to={`/assets/${schedule.asset.ulid}`}
                                className="hover:underline"
                            >
                                {schedule.asset.asset_code} —{' '}
                                {schedule.asset.name}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </DetailRow>
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.type')}
                    >
                        {t(
                            `asset_maintenance_schedule.type.${schedule.maintenance_type}`,
                        )}
                    </DetailRow>
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.frequency')}
                    >
                        {frequencyLabel}
                    </DetailRow>
                    <DetailRow
                        label={t(
                            'asset_maintenance_schedule.detail.next_due_date',
                        )}
                    >
                        {formatDate(schedule.next_due_date, { fallback: '—' })}
                    </DetailRow>
                    <DetailRow
                        label={t(
                            'asset_maintenance_schedule.detail.last_generated',
                        )}
                    >
                        {formatDate(schedule.last_generated_for_date, {
                            fallback: '—',
                        })}
                    </DetailRow>
                    <DetailRow
                        label={t(
                            'asset_maintenance_schedule.detail.estimated_cost',
                        )}
                    >
                        {schedule.estimated_cost !== null
                            ? formatCurrencyByRegionalSettings(
                                  Number(schedule.estimated_cost),
                                  {
                                      locale: FORMAT_LOCALE,
                                      minimumFractionDigits: 0,
                                  },
                              )
                            : '—'}
                    </DetailRow>
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.assignee')}
                    >
                        {schedule.assigned_to_employee
                            ? `${schedule.assigned_to_employee.employee_id} — ${schedule.assigned_to_employee.name}`
                            : '—'}
                    </DetailRow>
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.branch')}
                    >
                        {schedule.branch?.name ?? '—'}
                    </DetailRow>
                    <DetailRow
                        label={t(
                            'asset_maintenance_schedule.detail.created_by',
                        )}
                    >
                        {schedule.created_by?.name ?? '—'}
                    </DetailRow>
                    <DetailRow
                        label={t('asset_maintenance_schedule.detail.notes')}
                    >
                        <p className="whitespace-pre-wrap">
                            {schedule.notes ?? '—'}
                        </p>
                    </DetailRow>
                </div>

                <DialogFooter className="gap-2 sm:gap-2">
                    {canEdit && isScheduleDue(schedule) ? (
                        <Button
                            type="button"
                            onClick={onGenerate}
                            disabled={isGenerating}
                        >
                            {t('asset_maintenance_schedule.action.generate')}
                        </Button>
                    ) : null}
                    {canEdit ? (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onEdit}
                        >
                            {t('asset_maintenance_schedule.action.edit')}
                        </Button>
                    ) : null}
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('asset_maintenance_schedule.action.cancel')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
