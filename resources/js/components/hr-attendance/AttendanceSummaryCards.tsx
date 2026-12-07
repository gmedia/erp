'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import { type AttendanceMonthlySummaryRow } from '@/types/hr-attendance';
import { useQuery } from '@tanstack/react-query';
import { CalendarCheck, CalendarOff, Clock, UserX } from 'lucide-react';
import {
    ATTENDANCE_SUMMARY_QUERY_KEY,
    formatMinutesAsClock,
} from './hr-attendance-helpers';

interface Props {
    /** Bulan `YYYY-MM`; kosong = bulan berjalan. */
    month: string;
    branchId: string;
}

function resolvePeriod(month: string): { year: number; month: number } {
    const match = /^(\d{4})-(\d{2})$/.exec(month);
    if (match) {
        return { year: Number(match[1]), month: Number(match[2]) };
    }
    const now = new Date();
    return { year: now.getFullYear(), month: now.getMonth() + 1 };
}

function sum(
    rows: AttendanceMonthlySummaryRow[],
    key: keyof AttendanceMonthlySummaryRow,
): number {
    return rows.reduce((total, row) => total + Number(row[key]), 0);
}

/** Rekap bulanan seluruh karyawan (hadir, terlambat, alpa, cuti, jam kerja). */
export function AttendanceSummaryCards({ month, branchId }: Readonly<Props>) {
    const { t } = useTranslation();
    const period = resolvePeriod(month);

    const { data = [] } = useQuery<AttendanceMonthlySummaryRow[]>({
        queryKey: [...ATTENDANCE_SUMMARY_QUERY_KEY, period, branchId],
        queryFn: async () => {
            const response = await axiosInstance.get<{
                data: AttendanceMonthlySummaryRow[];
            }>('/api/attendance-records/monthly-summary', {
                params: {
                    ...period,
                    ...(branchId ? { branch_id: branchId } : {}),
                },
            });
            return response.data.data;
        },
    });

    const days = t('page.hr_attendance.summary.days_unit');

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="attendance-summary"
        >
            <KpiCard
                title={t('page.hr_attendance.summary.present')}
                icon={CalendarCheck}
                iconColor="text-success"
                formattedValue={`${sum(data, 'present_days')} ${days}`}
            >
                <p className="text-xs text-muted-foreground tabular-nums">
                    {formatMinutesAsClock(sum(data, 'total_work_minutes'))}{' '}
                    {t('page.hr_attendance.summary.work_hours_unit')}
                </p>
            </KpiCard>
            <KpiCard
                title={t('page.hr_attendance.summary.late')}
                icon={Clock}
                iconColor="text-warning"
                formattedValue={`${sum(data, 'late_days')} ${days}`}
            >
                <p className="text-xs text-muted-foreground tabular-nums">
                    {sum(data, 'total_late_minutes')}{' '}
                    {t('page.hr_attendance.summary.minutes_unit')}
                </p>
            </KpiCard>
            <KpiCard
                title={t('page.hr_attendance.summary.absent')}
                icon={UserX}
                iconColor="text-destructive-foreground"
                formattedValue={`${sum(data, 'absent_days')} ${days}`}
            />
            <KpiCard
                title={t('page.hr_attendance.summary.leave')}
                icon={CalendarOff}
                iconColor="text-info"
                formattedValue={`${sum(data, 'leave_days')} ${days}`}
            />
        </div>
    );
}
