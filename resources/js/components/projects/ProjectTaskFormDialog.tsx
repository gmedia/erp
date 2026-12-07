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
    idOrNull,
    projectTaskFormSchema,
    type ProjectTaskFormData,
} from './project-schemas';
import {
    collectDescendantIds,
    flattenTaskTree,
    TASK_STATUS_OPTIONS,
    type ProjectTaskItem,
} from './project-types';

/** Radix Select tidak menerima nilai kosong; sentinel ini dipetakan ke `null` saat simpan. */
const NO_PARENT = 'none';

interface ProjectTaskFormDialogProps {
    projectUlid: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah. */
    entity: ProjectTaskItem | null;
    /** Induk bawaan saat memakai "Tambah sub-tugas". */
    defaultParentId: number | null;
    allTasks: ProjectTaskItem[];
}

const getDefaults =
    (defaultParentId: number | null) =>
    (entity?: ProjectTaskItem | null): ProjectTaskFormData => ({
        code: entity?.code ?? '',
        name: entity?.name ?? '',
        description: entity?.description ?? '',
        status: entity?.status ?? 'todo',
        parent_task_id: String(
            (entity ? entity.parent_task_id : defaultParentId) ?? NO_PARENT,
        ),
        estimated_hours: entity ? String(Number(entity.estimated_hours)) : '',
        budget_amount: entity ? String(Number(entity.budget_amount)) : '',
        start_date: toDateInputValue(entity?.start_date),
        due_date: toDateInputValue(entity?.due_date),
    });

export function ProjectTaskFormDialog({
    projectUlid,
    open,
    onOpenChange,
    entity,
    defaultParentId,
    allTasks,
}: Readonly<ProjectTaskFormDialogProps>) {
    const { t } = useTranslation();
    const { save } = useProjectChildMutations(projectUlid, 'tasks');
    const [apiError, setApiError] = useState<string | null>(null);
    const isEdit = entity !== null;

    const form = useEntityForm<ProjectTaskFormData, ProjectTaskItem>({
        schema: projectTaskFormSchema,
        getDefaults: getDefaults(defaultParentId),
        entity,
    });

    useEffect(() => {
        if (open) {
            setApiError(null);
            form.reset(getDefaults(defaultParentId)(entity));
        }
    }, [open, entity, defaultParentId, form]);

    // Induk tidak boleh diri sendiri atau turunannya (backend menolak siklus dengan 422).
    const excluded = entity
        ? collectDescendantIds(allTasks, entity.id)
        : new Set<number>();

    const parentOptions = [
        {
            value: NO_PARENT,
            label: {
                key: 'page.projects.task.no_parent',
                fallback: 'No parent (top level)',
            },
        },
        ...flattenTaskTree(allTasks)
            .filter(({ task }) => !excluded.has(task.id))
            .map(({ task, depth }) => ({
                value: String(task.id),
                label: `${'— '.repeat(depth)}${task.code} · ${task.name}`,
            })),
    ];

    const handleSave = async (values: ProjectTaskFormData) => {
        setApiError(null);
        const payload = {
            code: values.code.trim(),
            name: values.name.trim(),
            description: blankToNull(values.description),
            status: values.status,
            parent_task_id: idOrNull(values.parent_task_id),
            estimated_hours: blankToNull(values.estimated_hours),
            budget_amount: blankToNull(values.budget_amount),
            start_date: blankToNull(values.start_date),
            due_date: blankToNull(values.due_date),
        };

        try {
            await save.mutateAsync({ ulid: entity?.ulid, payload });
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(
                extractApiErrorMessage(error) ??
                    t('page.projects.task.save_failed'),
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
                    ? t('page.projects.task.edit_title')
                    : t('page.projects.task.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={save.isPending}
            className="sm:max-w-[640px]"
        >
            {apiError ? (
                <div role="alert" data-testid="project-task-error">
                    <PageBanner
                        tone="destructive"
                        title={t('page.projects.task.error_title')}
                    >
                        {apiError}
                    </PageBanner>
                </div>
            ) : null}
            <div className="grid gap-3 sm:grid-cols-[10rem_1fr]">
                <InputField
                    name="code"
                    label={{
                        key: 'page.projects.task.code',
                        fallback: 'Code',
                    }}
                />
                <InputField
                    name="name"
                    label={{
                        key: 'page.projects.task.name',
                        fallback: 'Task name',
                    }}
                />
            </div>
            <SelectField
                name="parent_task_id"
                label={{
                    key: 'page.projects.task.parent',
                    fallback: 'Parent task',
                }}
                options={parentOptions}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField
                    name="status"
                    label={{
                        key: 'page.projects.task.status',
                        fallback: 'Status',
                    }}
                    options={TASK_STATUS_OPTIONS}
                />
                <InputField
                    name="estimated_hours"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.task.estimated_hours',
                        fallback: 'Estimated hours',
                    }}
                />
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
                <InputField
                    name="budget_amount"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.task.budget_amount',
                        fallback: 'Budget',
                    }}
                />
                <DatePickerField
                    name="start_date"
                    label={{
                        key: 'page.projects.task.start_date',
                        fallback: 'Start date',
                    }}
                />
                <DatePickerField
                    name="due_date"
                    label={{
                        key: 'page.projects.task.due_date',
                        fallback: 'Due date',
                    }}
                />
            </div>
            <TextareaField
                name="description"
                label={{
                    key: 'page.projects.task.description',
                    fallback: 'Description',
                }}
            />
        </EntityForm>
    );
}
