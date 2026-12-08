import * as z from 'zod';
import {
    MILESTONE_WRITABLE_STATUSES,
    PROJECT_BILLING_TYPES,
    PROJECT_STATUSES,
    TASK_STATUSES,
} from './project-types';

const MONEY_PATTERN = /^\d{1,16}(\.\d{1,2})?$/;
const PERCENT_PATTERN = /^(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)$/;
const HOURS_PATTERN = /^\d{1,8}(\.\d{1,2})?$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

const optionalMatching = (pattern: RegExp, message: string) =>
    z
        .string()
        .trim()
        .refine((value) => value === '' || pattern.test(value), { message });

const money = optionalMatching(
    MONEY_PATTERN,
    'validation.projects.amount_invalid',
);
const optionalDate = optionalMatching(
    DATE_PATTERN,
    'validation.projects.date_invalid',
);

function dateOrder(
    ctx: z.RefinementCtx,
    start: string,
    end: string,
    path: string,
) {
    if (start !== '' && end !== '' && end < start) {
        ctx.addIssue({
            code: 'custom',
            path: [path],
            message: 'validation.projects.date_range_invalid',
        });
    }
}

export function createProjectFormSchema(requireBranch: boolean) {
    return z
        .object({
            branch_id: z.string(),
            name: z
                .string()
                .trim()
                .min(1, { message: 'validation.projects.name_required' })
                .max(160),
            description: z.string().max(5000),
            billing_type: z.enum(PROJECT_BILLING_TYPES, {
                message: 'validation.projects.billing_required',
            }),
            status: z.enum(PROJECT_STATUSES),
            customer_id: z.string(),
            project_manager_id: z.string(),
            currency_id: z.string(),
            contract_value: money,
            budget_amount: money,
            start_date: optionalDate,
            target_end_date: optionalDate,
            attachment_upload_id: z.string(),
        })
        .superRefine((data, ctx) => {
            if (requireBranch && !/^[1-9]\d*$/.test(data.branch_id)) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['branch_id'],
                    message: 'validation.projects.branch_required',
                });
            }
            dateOrder(
                ctx,
                data.start_date,
                data.target_end_date,
                'target_end_date',
            );
        });
}

export type ProjectFormData = z.infer<
    ReturnType<typeof createProjectFormSchema>
>;

export const projectTaskFormSchema = z
    .object({
        code: z
            .string()
            .trim()
            .min(1, { message: 'validation.projects.code_required' })
            .max(30),
        name: z
            .string()
            .trim()
            .min(1, { message: 'validation.projects.name_required' })
            .max(160),
        description: z.string().max(5000),
        status: z.enum(TASK_STATUSES),
        parent_task_id: z.string(),
        estimated_hours: optionalMatching(
            HOURS_PATTERN,
            'validation.projects.hours_invalid',
        ),
        budget_amount: money,
        start_date: optionalDate,
        due_date: optionalDate,
    })
    .superRefine((data, ctx) =>
        dateOrder(ctx, data.start_date, data.due_date, 'due_date'),
    );

export type ProjectTaskFormData = z.infer<typeof projectTaskFormSchema>;

export function createProjectMemberFormSchema(isCreate: boolean) {
    return z.object({
        employee_id: z
            .string()
            .refine((value) => !isCreate || /^[1-9]\d*$/.test(value), {
                message: 'validation.projects.employee_required',
            }),
        role: z.string().trim().max(60),
        hourly_cost_rate: money,
        hourly_bill_rate: money,
        is_active: z.boolean(),
    });
}

export type ProjectMemberFormData = z.infer<
    ReturnType<typeof createProjectMemberFormSchema>
>;

export const projectMilestoneFormSchema = z.object({
    sequence: z.string().regex(/^[1-9]\d{0,3}$/, {
        message: 'validation.projects.sequence_invalid',
    }),
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.projects.name_required' })
        .max(160),
    description: z.string().max(5000),
    due_date: optionalDate,
    amount: money,
    percentage: optionalMatching(
        PERCENT_PATTERN,
        'validation.projects.percentage_invalid',
    ),
    status: z.enum(MILESTONE_WRITABLE_STATUSES),
});

export type ProjectMilestoneFormData = z.infer<
    typeof projectMilestoneFormSchema
>;

/** String kosong → null agar kolom opsional dikosongkan di backend. */
export function blankToNull(value: string): string | null {
    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

export function idOrNull(value: string): number | null {
    return /^[1-9]\d*$/.test(value) ? Number(value) : null;
}
