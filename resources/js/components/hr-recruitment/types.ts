import type { PaginatedResponse } from '@/components/wms/wms-types';

export type { PaginatedResponse };

export const VACANCY_STATUSES = [
    'draft',
    'open',
    'closed',
    'cancelled',
] as const;
export type VacancyStatus = (typeof VACANCY_STATUSES)[number];

export const EMPLOYMENT_TYPES = [
    'permanent',
    'contract',
    'internship',
] as const;
export type EmploymentType = (typeof EMPLOYMENT_TYPES)[number];

export const APPLICANT_STAGES = [
    'applied',
    'screening',
    'interview',
    'offer',
    'hired',
    'rejected',
    'withdrawn',
] as const;
export type ApplicantStage = (typeof APPLICANT_STAGES)[number];

export const OFFER_STATUSES = [
    'draft',
    'sent',
    'accepted',
    'declined',
    'expired',
] as const;
export type OfferStatus = (typeof OFFER_STATUSES)[number];

export const APPLICANT_TRANSITIONS: Record<ApplicantStage, ApplicantStage[]> = {
    applied: ['screening', 'rejected', 'withdrawn'],
    screening: ['applied', 'interview', 'rejected', 'withdrawn'],
    interview: ['screening', 'offer', 'rejected', 'withdrawn'],
    offer: ['interview', 'hired', 'rejected', 'withdrawn'],
    hired: [],
    rejected: [],
    withdrawn: [],
};

export const TERMINAL_STAGES: readonly ApplicantStage[] = [
    'hired',
    'rejected',
    'withdrawn',
];

export const BOARD_STAGES: readonly ApplicantStage[] = [
    'applied',
    'screening',
    'interview',
    'offer',
    'hired',
    'rejected',
    'withdrawn',
];

export interface JobVacancy {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    department_id: number | null;
    position_id: number | null;
    code: string;
    title: string;
    description: string | null;
    employment_type: EmploymentType;
    headcount: number | null;
    status: VacancyStatus;
    applicants_count?: number | null;
    opened_at: string | null;
    closed_at: string | null;
}

export interface JobApplicant {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    job_vacancy_id: number;
    name: string;
    email: string;
    phone: string | null;
    has_resume: boolean;
    source: string | null;
    stage: ApplicantStage;
    applied_at: string;
    notes: string | null;
    converted_employee_id: number | null;
}

export interface JobOfferApplicant {
    id: number;
    ulid: string;
    name: string;
    email: string;
    vacancy: {
        id: number;
        ulid: string;
        code: string;
        title: string;
    } | null;
}

export interface JobOffer {
    id: number;
    ulid: string;
    company_id: number;
    job_applicant_id: number;
    position_id: number | null;
    salary: string;
    status: OfferStatus;
    offered_at: string | null;
    responded_at: string | null;
    notes: string | null;
    applicant?: JobOfferApplicant | null;
}

export interface ConvertApplicantResponse {
    data: JobApplicant;
    employee: { id: number; ulid: string };
}
