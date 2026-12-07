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
    const defaults = useCallback(
        (item?: ProjectMilestoneItem | null) => getDefaults(nextSequence)(item),
        [nextSequence],
    );

    const buildPayload = (values: ProjectMilestoneFormData) => ({
        sequence: Number(values.sequence),
        name: values.name.trim(),
        description: blankToNull(values.description),
        due_date: blankToNull(values.due_date),
        amount: blankToNull(values.amount),
        percentage: blankToNull(values.percentage),
        status: values.status,
    });

    return (
        <ProjectSubEntityDialog
            projectUlid={projectUlid}
            open={open}
            onOpenChange={onOpenChange}
            entity={entity}
            resource="milestones"
            schema={projectMilestoneFormSchema}
            getDefaults={defaults}
            buildPayload={buildPayload}
        >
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
        </ProjectSubEntityDialog>
    );
}
