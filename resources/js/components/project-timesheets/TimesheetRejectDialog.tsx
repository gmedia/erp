'use client';

import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEffect, useState } from 'react';
import * as z from 'zod';
import { useTimesheetWorkflow } from './timesheet-api';
import type { TimesheetItem, TimesheetScope } from './timesheet-types';

const rejectSchema = z.object({
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.project_timesheets.reason_required' })
        .max(1000),
});
type RejectFormData = z.infer<typeof rejectSchema>;

const getDefaults = (): RejectFormData => ({ reason: '' });

export function TimesheetRejectDialog({
    scope,
    item,
    onClose,
}: Readonly<{
    scope: TimesheetScope;
    item: TimesheetItem | null;
    onClose: () => void;
}>) {
    const { t } = useTranslation();
    const workflow = useTimesheetWorkflow(scope);
    const [submitting, setSubmitting] = useState(false);
    const form = useEntityForm<RejectFormData>({
        schema: rejectSchema,
        getDefaults,
    });

    useEffect(() => {
        if (item) form.reset(getDefaults());
    }, [item, form]);

    const handleSubmit = async (values: RejectFormData) => {
        if (!item) return;
        setSubmitting(true);
        const ok = await workflow.run('reject', item, {
            reason: values.reason,
        });
        setSubmitting(false);
        if (ok) onClose();
    };

    return (
        <EntityForm
            form={form}
            open={item !== null}
            onOpenChange={(next) => {
                if (!next) onClose();
            }}
            title={t('page.project_timesheets.reject.title')}
            onSubmit={handleSubmit}
            submitLabel={t('page.project_timesheets.action.reject')}
            isLoading={submitting}
            className="sm:max-w-[480px]"
        >
            <TextareaField
                name="reason"
                label={{
                    key: 'page.project_timesheets.reject.reason',
                    fallback: 'Rejection reason',
                }}
            />
        </EntityForm>
    );
}
