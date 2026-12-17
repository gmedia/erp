export type PivotFrequency = 'daily' | 'weekly' | 'monthly';
export type PivotExportFormat = 'csv' | 'xlsx';
export type PivotDeliveryChannel = 'in_app' | 'email';
export type PivotDateWindow =
    | 'yesterday'
    | 'last_7_days'
    | 'last_30_days'
    | 'month_to_date'
    | 'previous_month'
    | 'quarter_to_date';

export const FREQUENCY_OPTIONS: readonly PivotFrequency[] = [
    'daily',
    'weekly',
    'monthly',
];

export const DATE_WINDOW_OPTIONS: readonly PivotDateWindow[] = [
    'yesterday',
    'last_7_days',
    'last_30_days',
    'month_to_date',
    'previous_month',
    'quarter_to_date',
];

export const WEEKDAY_OPTIONS: readonly number[] = [1, 2, 3, 4, 5, 6, 7];

export const HOUR_OPTIONS: readonly number[] = Array.from(
    { length: 24 },
    (_, hour) => hour,
);

export const EXPORT_FORMAT_OPTIONS: readonly PivotExportFormat[] = [
    'csv',
    'xlsx',
];

export const DELIVERY_CHANNEL_OPTIONS: readonly PivotDeliveryChannel[] = [
    'in_app',
    'email',
];

export const MAX_RECIPIENTS = 25;

export type PivotDefinitionOption = {
    id: number;
    ulid: string;
    name: string;
    dataset: string;
    is_shared: boolean;
};

export type PivotSchedule = {
    id: number;
    ulid: string;
    pivot_report_definition_id: number;
    owner_user_id: number;
    branch_id: number | null;
    name: string;
    frequency: PivotFrequency;
    run_hour_wib: number;
    day_of_week: number | null;
    day_of_month: number | null;
    date_window: PivotDateWindow;
    export_format: PivotExportFormat;
    delivery_channels: PivotDeliveryChannel[];
    recipient_user_ids: number[];
    is_active: boolean;
    next_run_at: string | null;
    last_run_at: string | null;
};

export type PivotSchedulePayload = {
    name: string;
    pivot_report_definition_id: number;
    branch_id: number | null;
    frequency: PivotFrequency;
    run_hour_wib: number;
    day_of_week: number | null;
    day_of_month: number | null;
    date_window: PivotDateWindow;
    export_format: PivotExportFormat;
    delivery_channels: PivotDeliveryChannel[];
    recipient_user_ids: number[];
    is_active: boolean;
};

export type PivotDelivery = {
    id: number;
    ulid: string;
    pivot_report_schedule_id: number;
    recipient_user_id: number;
    status: string;
    effective_branch_ids_json: number[] | null;
    row_count: number;
    reason_code: string | null;
    delivered_at: string | null;
    created_at: string | null;
};

export type PaginatedResponse<T> = {
    data: T[];
    current_page?: number;
    last_page?: number;
    total?: number;
};

export type PivotUserOption = {
    id: number;
    name: string;
};

export type PivotBranchOption = {
    id: number;
    name: string;
};

export function apiErrorMessage(error: unknown, fallback: string): string {
    const response = (error as { response?: { data?: { message?: string } } })
        ?.response;

    return response?.data?.message ?? fallback;
}

export function formatWibDateTime(
    value: string | null | undefined,
    locale: string,
): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    const formatter = new Intl.DateTimeFormat(
        locale === 'id' ? 'id-ID' : 'en-US',
        {
            timeZone: 'Asia/Jakarta',
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
        },
    );

    return `${formatter.format(date)} WIB`;
}

export function formatHourWib(hour: number): string {
    return `${String(hour).padStart(2, '0')}:00 WIB`;
}
