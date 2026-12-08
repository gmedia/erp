'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { PageBanner } from '@/components/common/PageBanner';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { extractApiErrorMessage } from '@/components/projects/project-mutations';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axios from '@/lib/axios';
import { formatDate } from '@/utils/formatters';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo, useState } from 'react';
import { TimesheetGridEditor } from './TimesheetGridEditor';
import {
    buildTimesheetPayload,
    createTimesheetFormSchema,
    getTimesheetDefaults,
    type TimesheetFormData,
} from './timesheet-schemas';
import {
    timesheetEndpoint,
    timesheetQueryKey,
    type TimesheetItem,
    type TimesheetScope,
} from './timesheet-types';
import { weekDates } from './timesheet-week';

interface TimesheetFormDialogProps {
    scope: TimesheetScope;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = timesheet baru. */
    entity: TimesheetItem | null;
}

export function TimesheetFormDialog({
    scope,
    open,
    onOpenChange,
    entity,
}: Readonly<TimesheetFormDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const isEdit = entity !== null;
    const isAdmin = scope === 'admin';
    const [apiError, setApiError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const schema = useMemo(
        () => createTimesheetFormSchema(isAdmin && !isEdit),
        [isAdmin, isEdit],
    );
    const form = useEntityForm<TimesheetFormData, TimesheetItem>({
        schema,
        getDefaults: getTimesheetDefaults,
        entity,
    });

    // Reset penuh setiap dialog dibuka: tanpa sisa baris/galat dari sesi sebelumnya.
    useEffect(() => {
        if (open) {
            setApiError(null);
            form.reset(getTimesheetDefaults(entity));
        }
    }, [open, entity, form]);

    const weekStart = form.watch('week_start_date');
    const weekEnd = weekDates(weekStart ?? '')[6];

    const handleSave = async (values: TimesheetFormData) => {
        setApiError(null);
        const built = buildTimesheetPayload(values, isAdmin && !isEdit);
        if ('error' in built) {
            setApiError(t(`page.project_timesheets.error.${built.error}`));

            return;
        }

        setSaving(true);
        try {
            const endpoint = timesheetEndpoint(scope);
            if (entity) {
                await axios.put(`${endpoint}/${entity.ulid}`, built.payload);
            } else {
                await axios.post(endpoint, built.payload);
            }
            await queryClient.invalidateQueries({
                queryKey: timesheetQueryKey(scope),
            });
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(
                extractApiErrorMessage(error) ??
                    t('page.project_timesheets.save_failed'),
            );
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            onSubmit={handleSave}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('page.project_timesheets.edit_title')
                    : t('page.project_timesheets.add_title')
            }
            submitLabel={
                isEdit
                    ? t('page.project_timesheets.save_changes')
                    : t('page.project_timesheets.create')
            }
            isLoading={saving}
            className="sm:max-w-[960px]"
        >
            {apiError ? (
                <div role="alert" data-testid="project-timesheet-error">
                    <PageBanner
                        tone="destructive"
                        title={t('page.project_timesheets.error_title')}
                    >
                        {apiError}
                    </PageBanner>
                </div>
            ) : null}
            {entity?.status === 'rejected' && entity.rejection_reason ? (
                <PageBanner
                    tone="warning"
                    title={t('page.project_timesheets.rejected_banner')}
                >
                    {entity.rejection_reason}
                </PageBanner>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-3">
                {isAdmin ? (
                    <AsyncSelectField
                        name="employee_id"
                        url="/api/employees"
                        disabled={isEdit}
                        initialLabel={entity?.employee?.name}
                        label={{
                            key: 'page.project_timesheets.field.employee',
                            fallback: 'Employee',
                        }}
                    />
                ) : null}
                <div className="grid gap-1">
                    <DatePickerField
                        name="week_start_date"
                        label={{
                            key: 'page.project_timesheets.field.week_start',
                            fallback: 'Week start (Monday)',
                        }}
                    />
                    {weekEnd ? (
                        <p className="text-xs text-muted-foreground">
                            {t('page.project_timesheets.field.week_end')}:{' '}
                            {formatDate(weekEnd)}
                        </p>
                    ) : null}
                </div>
                <SwitchField
                    name="strict_attendance"
                    label={{
                        key: 'page.project_timesheets.field.strict_attendance',
                        fallback: 'Strict attendance check',
                    }}
                />
            </div>
            <TimesheetGridEditor form={form} scope={scope} open={open} />
            <TextareaField
                name="notes"
                label={{
                    key: 'page.project_timesheets.field.notes',
                    fallback: 'Notes',
                }}
            />
        </EntityForm>
    );
}
