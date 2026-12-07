'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { PageBanner } from '@/components/common/PageBanner';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { toDateInputValue } from '@/utils/date-format';
import { useEffect, useState } from 'react';
import {
    extractApiErrorMessage,
    useProjectChildMutations,
} from './project-mutations';
import {
    blankToNull,
    projectMilestoneFormSchema,
    type ProjectMilestoneFormData,
} from './project-schemas';
import {
    MILESTONE_STATUS_OPTIONS,
    type ProjectMilestoneItem,
} from './project-types';

const getDefaults =
    (nextSequence: number) =>
    (entity?: ProjectMilestoneItem | null): ProjectMilestoneFormData => ({
        sequence: String(entity?.sequence ?? nextSequence),
        name: entity?.name ?? '',
        description: entity?.description ?? '',
        due_date: toDateInputValue(entity?.due_date),
        amount: entity ? String(Number(entity.amount)) : '',
        percentage:
            entity?.percentage === null || entity?.percentage === undefined
                ? ''
                : String(Number(entity.percentage)),
        status: (entity?.status === 'billed'
            ? 'pending'
            : (entity?.status ??
              'pending')) as ProjectMilestoneFormData['status'],
    });

export function ProjectMilestoneFormDialog({
    projectUlid,
    open,
    onOpenChange,
    entity,
    nextSequence,
}: Readonly<{
    projectUlid: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: ProjectMilestoneItem | null;
    nextSequence: number;
}>) {
    const { t } = useTranslation();
    const { save } = useProjectChildMutations(projectUlid, 'milestones');
    const [apiError, setApiError] = useState<string | null>(null);
    const isEdit = entity !== null;
    const defaults = getDefaults(nextSequence);
    const form = useEntityForm<ProjectMilestoneFormData, ProjectMilestoneItem>({
        schema: projectMilestoneFormSchema,
        getDefaults: defaults,
        entity,
    });

    useEffect(() => {
        if (open) {
            setApiError(null);
            form.reset(getDefaults(nextSequence)(entity));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, entity, form]);

    const handleSave = async (values: ProjectMilestoneFormData) => {
        setApiError(null);
        const payload = {
            sequence: Number(values.sequence),
            name: values.name.trim(),
            description: blankToNull(values.description),
            due_date: blankToNull(values.due_date),
            amount: blankToNull(values.amount),
            percentage: blankToNull(values.percentage),
            status: values.status,
        };

        try {
            await save.mutateAsync({ ulid: entity?.ulid, payload });
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(
                extractApiErrorMessage(error) ??
                    t('page.projects.milestone.save_failed'),
            );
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
                    ? t('page.projects.milestone.edit_title')
                    : t('page.projects.milestone.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={save.isPending}
        >
            {apiError ? (
                <div role="alert">
                    <PageBanner
                        tone="destructive"
                        title={t('page.projects.milestone.error_title')}
                    >
                        {apiError}
                    </PageBanner>
                </div>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-[8rem_1fr]">
                <InputField
                    name="sequence"
                    inputMode="numeric"
                    label={{
                        key: 'page.projects.milestone.sequence',
                        fallback: 'Sequence',
                    }}
                />
                <InputField
                    name="name"
                    label={{
                        key: 'page.projects.milestone.name',
                        fallback: 'Title',
                    }}
                />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <DatePickerField
                    name="due_date"
                    label={{
                        key: 'page.projects.milestone.due_date',
                        fallback: 'Due date',
                    }}
                />
                <SelectField
                    name="status"
                    label={{
                        key: 'page.projects.milestone.status',
                        fallback: 'Status',
                    }}
                    options={MILESTONE_STATUS_OPTIONS}
                />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <InputField
                    name="amount"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.milestone.amount',
                        fallback: 'Amount',
                    }}
                />
                <InputField
                    name="percentage"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.milestone.percentage',
                        fallback: 'Percentage',
                    }}
                />
            </div>
            <TextareaField
                name="description"
                label={{
                    key: 'page.projects.milestone.description',
                    fallback: 'Description',
                }}
            />
        </EntityForm>
    );
}
