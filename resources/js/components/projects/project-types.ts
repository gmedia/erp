import type { TranslatableLabel } from '@/components/common/TranslatedText';

export const PROJECT_STATUSES = [
    'draft',
    'active',
    'on_hold',
    'completed',
    'cancelled',
] as const;
export type ProjectStatus = (typeof PROJECT_STATUSES)[number];

export const PROJECT_BILLING_TYPES = [
    'fixed_price',
    'time_and_material',
    'milestone',
    'internal',
] as const;
export type ProjectBillingType = (typeof PROJECT_BILLING_TYPES)[number];

export const TASK_STATUSES = [
    'todo',
    'in_progress',
    'completed',
    'cancelled',
] as const;
export type ProjectTaskStatus = (typeof TASK_STATUSES)[number];

/** Status milestone yang boleh ditulis lewat API (`billed` hanya diset sistem). */
export const MILESTONE_WRITABLE_STATUSES = [
    'pending',
    'achieved',
    'cancelled',
] as const;

interface NamedRef {
    id: number;
    name: string;
}

export interface ProjectItem {
    id: number;
    ulid: string;
    project_number: string;
    name: string;
    description: string | null;
    billing_type: ProjectBillingType;
    status: ProjectStatus;
    contract_value: string;
    budget_amount: string;
    start_date: string | null;
    target_end_date: string | null;
    actual_end_date: string | null;
    attachment_path: string | null;
    branch: NamedRef | null;
    department: NamedRef | null;
    customer: NamedRef | null;
    sales_order: { id: number; ulid: string; order_number: string } | null;
    project_manager: NamedRef | null;
    currency: { id: number; code: string; name: string } | null;
}

export interface ProjectTaskItem {
    id: number;
    ulid: string;
    project_id: number;
    parent_task_id: number | null;
    code: string;
    name: string;
    description: string | null;
    status: ProjectTaskStatus;
    estimated_hours: string;
    budget_amount: string;
    start_date: string | null;
    due_date: string | null;
    sort_order: number;
}

export interface ProjectMemberItem {
    id: number;
    ulid: string;
    project_id: number;
    employee: NamedRef | null;
    role: string;
    hourly_cost_rate: string;
    hourly_bill_rate: string;
    is_active: boolean;
}

export interface ProjectMilestoneItem {
    id: number;
    ulid: string;
    project_id: number;
    sequence: number;
    name: string;
    description: string | null;
    due_date: string | null;
    amount: string;
    percentage: string | null;
    status: string;
    customer_invoice_id: number | null;
}

export interface ProjectPermissions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
}

export function statusOptions(
    prefix: string,
    values: readonly string[],
): { value: string; label: TranslatableLabel }[] {
    return values.map((value) => ({
        value,
        label: { key: `${prefix}.${value}`, fallback: value },
    }));
}

export const PROJECT_STATUS_OPTIONS = statusOptions(
    'page.projects.status',
    PROJECT_STATUSES,
);
export const PROJECT_BILLING_OPTIONS = statusOptions(
    'page.projects.billing',
    PROJECT_BILLING_TYPES,
);
export const TASK_STATUS_OPTIONS = statusOptions(
    'page.projects.task_status',
    TASK_STATUSES,
);
export const MILESTONE_STATUS_OPTIONS = statusOptions(
    'page.projects.milestone_status',
    MILESTONE_WRITABLE_STATUSES,
);

export interface TaskTreeNode {
    task: ProjectTaskItem;
    depth: number;
}

/** Urutan pra-order (induk lalu anak) dengan kedalaman; yatim (parent hilang) diperlakukan sebagai akar. */
export function flattenTaskTree(tasks: ProjectTaskItem[]): TaskTreeNode[] {
    const ids = new Set(tasks.map((task) => task.id));
    const childrenOf = new Map<number | null, ProjectTaskItem[]>();

    for (const task of tasks) {
        const parent =
            task.parent_task_id !== null && ids.has(task.parent_task_id)
                ? task.parent_task_id
                : null;
        childrenOf.set(parent, [...(childrenOf.get(parent) ?? []), task]);
    }

    const result: TaskTreeNode[] = [];
    const visit = (parent: number | null, depth: number, seen: Set<number>) => {
        for (const task of childrenOf.get(parent) ?? []) {
            if (seen.has(task.id)) continue;
            result.push({ task, depth });
            visit(task.id, depth + 1, new Set([...seen, task.id]));
        }
    };
    visit(null, 0, new Set());

    return result;
}

/** ID tugas + seluruh turunannya: dikecualikan dari pilihan induk agar tidak membentuk siklus. */
export function collectDescendantIds(
    tasks: ProjectTaskItem[],
    rootId: number,
): Set<number> {
    const collected = new Set<number>([rootId]);
    let grew = true;
    while (grew) {
        grew = false;
        for (const task of tasks) {
            if (
                task.parent_task_id !== null &&
                collected.has(task.parent_task_id) &&
                !collected.has(task.id)
            ) {
                collected.add(task.id);
                grew = true;
            }
        }
    }

    return collected;
}

/** Baris timesheet yang layak ditagih (mode time_and_material). */
export interface BillableEntry {
    id: number;
    work_date: string;
    timesheet_number: string | null;
    employee_name: string | null;
    task_name: string | null;
    hours: string;
    hourly_bill_rate: string;
    billable_amount: string;
}

/** Milestone `achieved` yang belum ditagih (mode milestone). */
export interface BillableMilestone {
    id: number;
    sequence: number;
    name: string;
    due_date: string | null;
    amount: string;
}

export interface BillableItems {
    mode: 'time_and_material' | 'milestone';
    billable: boolean;
    entries: BillableEntry[];
    milestones: BillableMilestone[];
}

export interface BilledInvoice {
    id: number;
    invoice_number: string;
    invoice_date: string;
    due_date: string;
    status: string;
    subtotal: string;
    tax_amount: string;
    grand_total: string;
}

export interface ContractPosition {
    contract_value: string;
    cumulative_billed: string;
    cumulative_recognized_revenue: string;
    unbilled_revenue: string;
    deferred_revenue: string;
}

export interface RevenueRecognitionItem {
    id: number;
    ulid: string;
    period_year: number;
    period_month: number;
    recognition_date: string;
    estimated_total_cost: string;
    actual_cost_to_date: string;
    completion_percentage: string;
    cumulative_recognized_revenue: string;
    period_recognized_revenue: string;
    unbilled_revenue_delta: string;
    deferred_revenue_delta: string;
    status: string;
    notes: string | null;
    journal_entry: { id: number; entry_number: string } | null;
}

export interface TaxGroupOption {
    id: number;
    code: string;
    name: string;
}

/** Izin aksi keuangan proyek pada halaman detail. */
export interface ProjectFinancePermissions {
    canBill: boolean;
    canRecognize: boolean;
    canViewProfitability: boolean;
}
