export const PERSONAL_DATA_INCIDENTS_ENDPOINT = '/api/personal-data-incidents';
export const PERSONAL_DATA_INCIDENTS_QUERY_KEY = [
    'personal-data-incidents',
] as const;

export const INCIDENT_SEVERITIES = [
    'low',
    'medium',
    'high',
    'critical',
] as const;
export const INCIDENT_STATUSES = [
    'detected',
    'assessing',
    'notified',
    'closed',
] as const;
export const INCIDENT_DEADLINE_STATES = [
    'overdue',
    'approaching',
    'on_track',
] as const;
export const INCIDENT_DATA_CATEGORIES = [
    'identity',
    'contact',
    'financial',
    'employment',
    'transaction',
    'credentials',
    'location',
    'other',
] as const;

export type IncidentSeverity = (typeof INCIDENT_SEVERITIES)[number];
export type IncidentStatus = (typeof INCIDENT_STATUSES)[number];
export type IncidentDeadlineState = (typeof INCIDENT_DEADLINE_STATES)[number];
export type IncidentDataCategory = (typeof INCIDENT_DATA_CATEGORIES)[number];

export interface UserReference {
    id: number;
    name: string;
}

export interface BranchReference {
    id: number;
    name: string;
}

export interface PersonalDataIncident {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: BranchReference | null;
    incident_number: string;
    title: string;
    severity: IncidentSeverity;
    status: IncidentStatus;
    close_pending: boolean;
    detected_at: string;
    deadline_at: string;
    deadline_state: IncidentDeadlineState | null;
    remaining_seconds: number | null;
    remaining_hours: number | null;
    is_approaching: boolean;
    is_overdue: boolean;
    affected_data_categories: IncidentDataCategory[];
    estimated_affected_count: number | null;
    summary: string;
    containment_actions: string | null;
    authority_notified_at: string | null;
    subjects_notified_at: string | null;
    notification_reference: string | null;
    reported_by: UserReference | null;
    closed_by: UserReference | null;
    close_approved_by: UserReference | null;
    closed_at: string | null;
    closure_notes: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export type IncidentStepAction = 'assess' | 'notify' | 'request-close';

export function isIncidentOpen(incident: PersonalDataIncident): boolean {
    return incident.status !== 'closed';
}
