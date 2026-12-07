'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { memo } from 'react';
import {
    HrOvertimeDayTypeBadge,
    HrOvertimeStatusBadge,
} from './HrOvertimeBadges';
import {
    type OvertimePermissions,
    type OvertimeRequestItem,
    resolveOvertimeActions,
    shortTime,
} from './hr-overtime-helpers';
import type { useOvertimeWorkflow } from './useOvertimeWorkflow';

type OvertimeWorkflow = ReturnType<typeof useOvertimeWorkflow>;

interface OvertimeRequestDetailDialogProps {
    item: OvertimeRequestItem | null;
    workflow: OvertimeWorkflow;
    permissions: OvertimePermissions;
    onClose: () => void;
    onReject: (item: OvertimeRequestItem) => void;
}

function ActionButton({
    labelKey,
    fallback,
    variant,
    onClick,
}: Readonly<{
    labelKey: string;
    fallback: string;
    variant?: 'outline' | 'destructive';
    onClick: () => void;
}>) {
    return (
        <Button variant={variant} onClick={onClick}>
            <LabelText label={{ key: labelKey, fallback }} />
        </Button>
    );
}

export const OvertimeRequestDetailDialog = memo(
    function OvertimeRequestDetailDialog({
        item,
        workflow,
        permissions,
        onClose,
        onReject,
    }: Readonly<OvertimeRequestDetailDialogProps>) {
        const { t } = useTranslation();

        if (!item) {
            return null;
        }

        const allowed = resolveOvertimeActions(item, permissions);

        return (
            <ViewModalShell
                open
                onClose={onClose}
                title={item.request_number}
                description={t('page.hr_overtime.detail.description')}
                footer={
                    <div className="flex flex-wrap justify-end gap-2">
                        {allowed.submit ? (
                            <ActionButton
                                labelKey="page.hr_overtime.action.submit"
                                fallback="Submit"
                                variant="outline"
                                onClick={() => workflow.request('submit', item)}
                            />
                        ) : null}
                        {allowed.approve ? (
                            <ActionButton
                                labelKey="page.hr_overtime.action.approve"
                                fallback="Approve"
                                onClick={() =>
                                    workflow.request('approve', item)
                                }
                            />
                        ) : null}
                        {allowed.reject ? (
                            <ActionButton
                                labelKey="page.hr_overtime.action.reject"
                                fallback="Reject"
                                variant="destructive"
                                onClick={() => onReject(item)}
                            />
                        ) : null}
                        {allowed.cancel ? (
                            <ActionButton
                                labelKey="page.hr_overtime.action.cancel"
                                fallback="Cancel"
                                variant="outline"
                                onClick={() => workflow.request('cancel', item)}
                            />
                        ) : null}
                    </div>
                }
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <ViewField
                        label={t('page.hr_overtime.column.employee')}
                        value={item.employee?.name ?? ''}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.branch')}
                        value={item.branch?.name ?? ''}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.overtime_date')}
                        value={formatDateByRegionalSettings(item.overtime_date)}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.time_range')}
                        value={`${shortTime(item.start_time)} – ${shortTime(item.end_time)}${item.is_overnight ? ' +1' : ''}`}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.duration')}
                        value={formatNumberByRegionalSettings(
                            item.duration_minutes / 60,
                            { minimumFractionDigits: 2 },
                        )}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.multiplier_hours')}
                        value={formatNumberByRegionalSettings(
                            item.multiplier_hours,
                            { minimumFractionDigits: 2 },
                        )}
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.day_type')}
                        value={
                            <HrOvertimeDayTypeBadge dayType={item.day_type} />
                        }
                    />
                    <ViewField
                        label={t('page.hr_overtime.column.status')}
                        value={<HrOvertimeStatusBadge status={item.status} />}
                    />
                    <div className="sm:col-span-2">
                        <ViewField
                            label={t('page.hr_overtime.form.reason')}
                            value={item.reason}
                        />
                    </div>
                    {item.rejection_reason ? (
                        <div className="sm:col-span-2">
                            <ViewField
                                label={t('page.hr_overtime.reject.reason')}
                                value={item.rejection_reason}
                            />
                        </div>
                    ) : null}
                </div>
            </ViewModalShell>
        );
    },
);
