export const PERSONAL_DATA_ENDPOINT = '/api/personal-data-requests';
export const PERSONAL_DATA_QUERY_KEY = ['personal-data-requests'] as const;

export const REQUEST_TYPES = ['access', 'correction', 'deletion'] as const;
export const REQUEST_STATUSES = [
    'received',
    'verified',
    'approved',
    'completed',
    'rejected',
] as const;
export const SUBJECT_TYPES = [
    'employee',
    'customer',
    'supplier',
    'job_applicant',
] as const;
export const REQUESTER_RELATIONS = ['self', 'guardian', 'attorney'] as const;
export const DEADLINE_STATES = ['overdue', 'due_soon'] as const;

export type RequestType = (typeof REQUEST_TYPES)[number];
export type RequestStatus = (typeof REQUEST_STATUSES)[number];
export type SubjectType = (typeof SUBJECT_TYPES)[number];
export type RequesterRelation = (typeof REQUESTER_RELATIONS)[number];

export const REQUEST_STEPS = [
    'registered',
    'verified',
    'exported',
    'approved',
    'completed',
    'rejected',
    'notified',
] as const;

export interface RequestStep {
    at: string;
    by: { id: number; name: string } | null;
}

export interface DeletionSummaryData {
    anonymised: {
        table: string;
        rows: number;
        columns: string[];
        deleted: boolean;
    }[];
    kept: { table: string; rows: number; reason: string }[];
    files: number;
    audit_log_rows: number;
    documents_to_archive: number;
}

export interface DeletionPreview extends DeletionSummaryData {
    holds: { code: string; count: number; message: string }[];
}

export interface PersonalDataRequest {
    id: number;
    ulid: string;
    request_number: string;
    type: RequestType;
    status: RequestStatus;
    subject: { type: SubjectType; ulid: string; name: string | null };
    requester_relation: RequesterRelation;
    requester_name: string | null;
    requester_contact: string | null;
    description: string | null;
    received_at: string;
    due_at: string;
    deadline_state: (typeof DEADLINE_STATES)[number] | null;
    notification_state: 'recorded' | 'missing' | 'outside_window' | null;
    verification_note: string | null;
    completion_note: string | null;
    rejection_reason: string | null;
    documents_archived: boolean;
    has_pending_files: boolean;
    result: DeletionSummaryData | null;
    steps: Record<(typeof REQUEST_STEPS)[number], RequestStep | null>;
}

/** Langkah yang membuka dialog isian; `execute` memakai dialog konfirmasi. */
export type StepAction =
    'verify' | 'reject' | 'complete' | 'notify' | 'approve';

export function isOpen(request: PersonalDataRequest): boolean {
    return ['received', 'verified', 'approved'].includes(request.status);
}

/** Halaman data yang sudah ada, tempat perbaikan dilakukan. */
export function subjectRecordPath({
    subject,
}: PersonalDataRequest): string | null {
    if (subject.name === null) {
        return null;
    }

    const search = `?search=${encodeURIComponent(subject.name)}`;

    switch (subject.type) {
        case 'employee':
            return `/employees${search}`;
        case 'customer':
            return `/customers${search}`;
        case 'supplier':
            return `/suppliers${search}`;
        case 'job_applicant':
            return '/hr/recruitment/applicants';
    }
}
