import { fetchAllPages } from '@/components/projects/project-api';
import type { ProjectTaskItem } from '@/components/projects/project-types';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import {
    timesheetEndpoint,
    timesheetProjectsEndpoint,
    timesheetQueryKey,
    type TimesheetItem,
    type TimesheetScope,
} from './timesheet-types';
import { weekDates } from './timesheet-week';

export type TimesheetAction = 'submit' | 'approve' | 'reject';

interface AttendanceApiRow {
    attendance_date: string;
    work_minutes: number | null;
    clock_in_at: string | null;
    clock_out_at: string | null;
}

/** Jam kerja satu hari dari absensi: `work_minutes`, atau selisih clock-in/out bila kosong. */
export function attendanceRowHours(row: AttendanceApiRow): number {
    let minutes = Number(row.work_minutes ?? 0);
    if (minutes <= 0 && row.clock_in_at && row.clock_out_at) {
        minutes = Math.max(
            0,
            Math.floor(
                (new Date(row.clock_out_at).getTime() -
                    new Date(row.clock_in_at).getTime()) /
                    60000,
            ),
        );
    }

    return Math.round((minutes / 60) * 100) / 100;
}

/**
 * Jam absensi HRM per tanggal untuk satu karyawan dan satu minggu (baca saja). `null` = data
 * absensi tidak dapat dimuat (mis. tanpa izin HRM); indikator disembunyikan, bukan error.
 */
export function useWeekAttendanceHours(
    scope: TimesheetScope,
    employeeId: string,
    weekStart: string,
    enabled: boolean,
) {
    const dates = weekDates(weekStart);
    const first = dates[0] ?? '';
    const last = dates[dates.length - 1] ?? '';
    const ready =
        enabled &&
        first !== '' &&
        (scope === 'ess' || /^[1-9]\d*$/.test(employeeId));

    return useQuery<Record<string, number> | null>({
        queryKey: ['project-timesheet-attendance', scope, employeeId, first],
        enabled: ready,
        staleTime: 30_000,
        queryFn: async () => {
            try {
                const rows =
                    scope === 'admin'
                        ? await fetchAllPages<AttendanceApiRow>(
                              '/api/attendance-records',
                              {
                                  employee_id: employeeId,
                                  start_date: first,
                                  end_date: last,
                              },
                          )
                        : (
                              await Promise.all(
                                  [
                                      ...new Set([
                                          first.slice(0, 7),
                                          last.slice(0, 7),
                                      ]),
                                  ].map((month) =>
                                      fetchAllPages<AttendanceApiRow>(
                                          '/api/ess/attendance',
                                          { month },
                                      ),
                                  ),
                              )
                          ).flat();

                const hours: Record<string, number> = {};
                for (const row of rows) {
                    if (
                        row.attendance_date >= first &&
                        row.attendance_date <= last
                    ) {
                        hours[row.attendance_date] = attendanceRowHours(row);
                    }
                }

                return hours;
            } catch {
                return null;
            }
        },
    });
}

/** Aksi workflow timesheet (submit/approve/reject) memakai ULID; menyegarkan daftar setelahnya. */
export function useTimesheetWorkflow(scope: TimesheetScope) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [busy, setBusy] = useState(false);

    const run = useCallback(
        async (
            action: TimesheetAction,
            item: Pick<TimesheetItem, 'ulid'>,
            body?: Record<string, unknown>,
        ): Promise<boolean> => {
            setBusy(true);
            try {
                await axios.post(
                    `${timesheetEndpoint(scope)}/${item.ulid}/${action}`,
                    body,
                );
                await queryClient.invalidateQueries({
                    queryKey: timesheetQueryKey(scope),
                });

                return true;
            } catch (error: unknown) {
                handleApiError(
                    error,
                    t(`page.project_timesheets.action_failed.${action}`),
                );

                return false;
            } finally {
                setBusy(false);
            }
        },
        [queryClient, scope, t],
    );

    return { busy, run };
}

/** Tugas WBS satu proyek (opsional pada baris timesheet); kosong bila proyek belum dipilih. */
export function useProjectTaskOptions(
    projectUlid: string,
    scope: TimesheetScope,
) {
    return useQuery<ProjectTaskItem[]>({
        queryKey: ['project-timesheet-tasks', scope, projectUlid],
        enabled: projectUlid !== '',
        queryFn: () =>
            fetchAllPages<ProjectTaskItem>(
                `${timesheetProjectsEndpoint(scope)}/${projectUlid}/tasks`,
            ),
    });
}

/** Ringkasan KPI daftar: total jam, jam tertagih, dan jumlah menunggu persetujuan. */
export interface TimesheetKpis {
    totalHours: number;
    billableHours: number;
    awaitingApproval: number;
    approved: number;
}

export function useTimesheetKpis(scope: TimesheetScope) {
    return useQuery<TimesheetKpis>({
        queryKey: [...timesheetQueryKey(scope), 'kpis'],
        queryFn: async () => {
            const rows = await fetchAllPages<TimesheetItem>(
                timesheetEndpoint(scope),
            );

            return {
                totalHours: rows.reduce(
                    (sum, r) => sum + Number(r.total_hours),
                    0,
                ),
                billableHours: rows.reduce(
                    (sum, r) => sum + Number(r.total_billable_hours),
                    0,
                ),
                awaitingApproval: rows.filter((r) => r.status === 'submitted')
                    .length,
                approved: rows.filter((r) => r.status === 'approved').length,
            };
        },
    });
}
