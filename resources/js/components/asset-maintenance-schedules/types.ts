export const MAINTENANCE_SCHEDULES_ENDPOINT =
    '/api/asset-maintenance-schedules';
export const MAINTENANCE_SCHEDULES_QUERY_KEY = [
    'asset-maintenance-schedules',
] as const;

export const MAINTENANCE_TYPES = [
    'preventive',
    'corrective',
    'calibration',
    'other',
] as const;

export const MAINTENANCE_FREQUENCIES = [
    'weekly',
    'monthly',
    'quarterly',
    'semi_annual',
    'annual',
    'custom_days',
] as const;

export const DUE_STATES = ['due', 'upcoming', 'inactive'] as const;

export type MaintenanceType = (typeof MAINTENANCE_TYPES)[number];
export type MaintenanceFrequency = (typeof MAINTENANCE_FREQUENCIES)[number];
export type DueState = (typeof DUE_STATES)[number];

export interface ScheduleAssetSummary {
    id: number;
    ulid: string;
    asset_code: string;
    name: string;
}

export interface ScheduleEmployeeSummary {
    id: number;
    employee_id: string;
    name: string;
}

export interface AssetMaintenanceSchedule {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    asset_id: number;
    asset: ScheduleAssetSummary | null;
    title: string;
    maintenance_type: MaintenanceType;
    frequency: MaintenanceFrequency;
    interval_days: number | null;
    next_due_date: string;
    last_generated_for_date: string | null;
    estimated_cost: string | null;
    assigned_to_employee_id: number | null;
    assigned_to_employee: ScheduleEmployeeSummary | null;
    notes: string | null;
    is_active: boolean;
    created_by_user_id: number | null;
    created_by: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export function isScheduleDue(schedule: AssetMaintenanceSchedule): boolean {
    if (!schedule.is_active) {
        return false;
    }

    const today = new Date();
    const year = today.getFullYear();
    const month = String(today.getMonth() + 1).padStart(2, '0');
    const day = String(today.getDate()).padStart(2, '0');
    const todayString = `${year}-${month}-${day}`;

    return schedule.next_due_date <= todayString;
}
