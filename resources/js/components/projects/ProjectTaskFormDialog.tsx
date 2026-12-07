'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { toDateInputValue } from '@/utils/date-format';
import { useCallback } from 'react';
import { ProjectSubEntityDialog } from './ProjectSubEntityDialog';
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
    const defaults = useCallback(
        (item?: ProjectTaskItem | null) => getDefaults(defaultParentId)(item),
        [defaultParentId],
    );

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

    const buildPayload = (values: ProjectTaskFormData) => ({
        code: values.code.trim(),
        name: values.name.trim(),
        description: blankToNull(values.description),
        status: values.status,
        parent_task_id: idOrNull(values.parent_task_id),
        estimated_hours: blankToNull(values.estimated_hours),
        budget_amount: blankToNull(values.budget_amount),
        start_date: blankToNull(values.start_date),
        due_date: blankToNull(values.due_date),
    });

    return (
        <ProjectSubEntityDialog
            projectUlid={projectUlid}
            open={open}
            onOpenChange={onOpenChange}
            entity={entity}
            resource="tasks"
            schema={projectTaskFormSchema}
            getDefaults={defaults}
            buildPayload={buildPayload}
            className="sm:max-w-[640px]"
            errorTestId="project-task-error"
        >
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
        </ProjectSubEntityDialog>
    );
}
