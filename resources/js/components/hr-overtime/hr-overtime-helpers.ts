import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import type { MobileColumnRole } from '@/types/table';
import type { CellContext, ColumnDef } from '@tanstack/react-table';
import { createElement, type ReactNode } from 'react';

export const OVERTIME_STATUSES = [
    'draft',
    'pending_approval',
    'approved',
    'rejected',
    'cancelled',
] as const;

export type OvertimeStatus = (typeof OVERTIME_STATUSES)[number];

export const OVERTIME_DAY_TYPES = [
    'workday',
    'weekend_5day',
    'weekend_6day',
    'holiday',
] as const;

export type OvertimeDayType = (typeof OVERTIME_DAY_TYPES)[number];

export interface OvertimeEmployeeRef {
    id: number;
    name: string;
}

export interface OvertimeBranchRef {
    id: number;
    name: string;
}

export interface OvertimeRequestItem {
    id: number;
    ulid: string;
    request_number: string;
    employee_id: number;
    branch_id: number;
    company_id: number | null;
    employee?: OvertimeEmployeeRef | null;
    branch?: OvertimeBranchRef | null;
    overtime_date: string;
    start_time: string;
    end_time: string;
    is_overnight: boolean;
    day_type: OvertimeDayType;
    duration_minutes: number;
    multiplier_hours: string;
    hourly_divisor_snapshot: number;
    reason: string;
    status: OvertimeStatus;
    is_locked_by_payroll: boolean;
    rejection_reason: string | null;
}

export interface OvertimeRateConfigItem {
    id: number;
    ulid: string;
    day_type: OvertimeDayType;
    hour_tier_from: number;
    hour_tier_to: number | null;
    multiplier: string;
    hourly_divisor: number;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
}

export const OVERTIME_STATUS_OPTIONS = OVERTIME_STATUSES.map((value) => ({
    value,
    label: { key: `page.hr_overtime.status.${value}`, fallback: value },
}));

export const OVERTIME_DAY_TYPE_OPTIONS = OVERTIME_DAY_TYPES.map((value) => ({
    value,
    label: { key: `page.hr_overtime.day_type.${value}`, fallback: value },
}));

export function canEditOvertime(item: OvertimeRequestItem): boolean {
    return item.status === 'draft' && !item.is_locked_by_payroll;
}

export function canSubmitOvertime(item: OvertimeRequestItem): boolean {
    return canEditOvertime(item);
}

export function canApproveOvertime(item: OvertimeRequestItem): boolean {
    return item.status === 'pending_approval' && !item.is_locked_by_payroll;
}

export function canRejectOvertime(item: OvertimeRequestItem): boolean {
    return canApproveOvertime(item);
}

export function canCancelOvertime(item: OvertimeRequestItem): boolean {
    return (
        (item.status === 'draft' || item.status === 'pending_approval') &&
        !item.is_locked_by_payroll
    );
}

export function canDeleteOvertime(item: OvertimeRequestItem): boolean {
    return canEditOvertime(item);
}

/** Jam dari format `HH:MM:SS` ke `HH:MM` untuk tampilan. */
export function shortTime(value: string): string {
    return value.slice(0, 5);
}

/** Izin `hr_overtime.*` pemakai yang membatasi aksi mutasi di UI. */
export interface OvertimePermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canApprove: boolean;
}

/** Aksi tersedia = status/kunci payroll mengizinkan DAN pemakai punya izin. */
export function resolveOvertimeActions(
    item: OvertimeRequestItem,
    permissions: OvertimePermissions,
) {
    return {
        edit: permissions.canEdit && canEditOvertime(item),
        delete: permissions.canDelete && canDeleteOvertime(item),
        submit: permissions.canCreate && canSubmitOvertime(item),
        approve: permissions.canApprove && canApproveOvertime(item),
        reject: permissions.canApprove && canRejectOvertime(item),
        cancel: permissions.canEdit && canCancelOvertime(item),
    };
}

export interface MetaColumnOptions<T> {
    id: string;
    /** Kunci properti atau fungsi akses nilai kolom. */
    accessor: (keyof T & string) | ((row: T) => unknown);
    label: TranslatableLabel;
    mobile: MobileColumnRole;
    cell: (context: CellContext<T, unknown>) => ReactNode;
}

/**
 * Kolom tabel dengan header berlabel + meta kartu ponsel (label header = label kartu).
 * Menggantikan blok kolom 18 baris yang berulang di kolom pengajuan dan tarif lembur.
 */
export function createMetaColumn<T>({
    id,
    accessor,
    label,
    mobile,
    cell,
}: MetaColumnOptions<T>): ColumnDef<T> {
    const base = {
        id,
        header: () => createElement(LabelText, { label }),
        meta: { headerLabel: label, mobileLabel: label, mobile },
        cell,
    };

    return typeof accessor === 'function'
        ? { ...base, accessorFn: accessor }
        : { ...base, accessorKey: accessor };
}
