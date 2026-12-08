import type { TimesheetItem } from './timesheet-types';
import { isTimesheetEditable } from './timesheet-types';

export interface TimesheetPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canApprove: boolean;
}

export interface TimesheetViewer {
    /** Id user yang login (pembanding `submitted_by`). */
    userId: number | null;
    /** Id karyawan milik user yang login (pembanding `employee_id`). */
    employeeId: number | null;
}

export interface AllowedTimesheetActions {
    edit: boolean;
    delete: boolean;
    submit: boolean;
    approve: boolean;
    reject: boolean;
}

/**
 * Pemisahan tugas (EnforcesApprovalSoD): pengaju dan karyawan pemilik timesheet tidak boleh
 * memutuskannya. Backend tetap otoritas (403); UI hanya menyembunyikan aksi yang pasti ditolak.
 */
export function violatesSoD(
    item: Pick<TimesheetItem, 'submitted_by' | 'employee_id'>,
    viewer: TimesheetViewer,
): boolean {
    const isSubmitter =
        viewer.userId !== null && item.submitted_by === viewer.userId;
    const isOwner =
        viewer.employeeId !== null && item.employee_id === viewer.employeeId;

    return isSubmitter || isOwner;
}

export function resolveTimesheetActions(
    item: TimesheetItem,
    permissions: TimesheetPermissions,
    viewer: TimesheetViewer,
): AllowedTimesheetActions {
    const editable = isTimesheetEditable(item.status);
    const decidable =
        permissions.canApprove &&
        item.status === 'submitted' &&
        !violatesSoD(item, viewer);

    return {
        edit: permissions.canEdit && editable,
        delete: permissions.canDelete && item.status === 'draft',
        submit: permissions.canCreate && editable && item.entries.length > 0,
        approve: decidable,
        reject: decidable,
    };
}
