import { statusOptions } from '@/components/projects/project-types';

export const TIMESHEET_STATUSES = [
    'draft',
    'submitted',
    'approved',
    'rejected',
] as const;
export type TimesheetStatus = (typeof TIMESHEET_STATUSES)[number];

export const TIMESHEET_STATUS_OPTIONS = statusOptions(
    'page.project_timesheets.status',
    TIMESHEET_STATUSES,
);

export const TIMESHEETS_ENDPOINT = '/api/project-timesheets';
export const TIMESHEETS_QUERY_KEY = ['project-timesheets'];
export const ESS_TIMESHEETS_ENDPOINT = '/api/ess/timesheets';
export const ESS_TIMESHEETS_QUERY_KEY = ['ess-project-timesheets'];

/** `admin` = `/projects/timesheets` (manajer); `ess` = tab Timesheets di portal karyawan. */
export type TimesheetScope = 'admin' | 'ess';

export function timesheetEndpoint(scope: TimesheetScope): string {
    return scope === 'admin' ? TIMESHEETS_ENDPOINT : ESS_TIMESHEETS_ENDPOINT;
}

/** Lookup proyek untuk grid timesheet; ESS memakai endpoint khusus (tanpa izin `project`). */
export function timesheetProjectsEndpoint(scope: TimesheetScope): string {
    return scope === 'admin' ? '/api/projects' : '/api/ess/projects';
}

export function timesheetQueryKey(scope: TimesheetScope): string[] {
    return scope === 'admin' ? TIMESHEETS_QUERY_KEY : ESS_TIMESHEETS_QUERY_KEY;
}

interface NamedRef {
    id: number;
    name: string;
}

export interface TimesheetEntryItem {
    id: number;
    project_id: number;
    project: {
        id: number;
        ulid: string;
        project_number: string;
        name: string;
    } | null;
    project_task_id: number | null;
    task: { id: number; ulid: string; code: string; name: string } | null;
    work_date: string;
    hours: string;
    is_billable: boolean;
    attendance_warning: string | null;
    description: string | null;
}

export interface TimesheetAttendanceWarning {
    work_date: string;
    code: string;
    message: string;
}

export interface TimesheetItem {
    id: number;
    ulid: string;
    timesheet_number: string;
    branch_id: number | null;
    branch: NamedRef | null;
    employee_id: number;
    employee: NamedRef | null;
    week_start_date: string;
    week_end_date: string;
    status: TimesheetStatus;
    total_hours: string;
    total_billable_hours: string;
    notes: string | null;
    submitted_by: number | null;
    rejection_reason: string | null;
    entries: TimesheetEntryItem[];
    attendance_warnings: TimesheetAttendanceWarning[];
}

/** Baris payload `entries[]` yang dikirim ke API (satu baris per proyek/tugas/tanggal). */
export interface TimesheetEntryPayload {
    project_id: number;
    project_task_id: number | null;
    work_date: string;
    hours: string;
    is_billable: boolean;
    description: string | null;
}

export interface TimesheetPayload {
    employee_id?: number;
    week_start_date: string;
    notes: string | null;
    strict_attendance: boolean;
    entries: TimesheetEntryPayload[];
}

export function isTimesheetEditable(status: string): boolean {
    return status === 'draft' || status === 'rejected';
}
