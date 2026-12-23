'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { useMemo } from 'react';
import { ProjectSubEntityDialog } from './ProjectSubEntityDialog';
import {
    createProjectMemberFormSchema,
    type ProjectMemberFormData,
} from './project-schemas';
import type { ProjectMemberItem } from './project-types';

const getDefaults = (
    entity?: ProjectMemberItem | null,
): ProjectMemberFormData => ({
    employee_id: entity?.employee ? String(entity.employee.id) : '',
    role: entity?.role ?? '',
    hourly_cost_rate: entity ? String(Number(entity.hourly_cost_rate)) : '',
    hourly_bill_rate: entity ? String(Number(entity.hourly_bill_rate)) : '',
    is_active: entity?.is_active ?? true,
});

export function ProjectMemberFormDialog({
    projectUlid,
    open,
    onOpenChange,
    entity,
}: Readonly<{
    projectUlid: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: ProjectMemberItem | null;
}>) {
    const isEdit = entity !== null;
    const schema = useMemo(
        () => createProjectMemberFormSchema(!isEdit),
        [isEdit],
    );

    const buildPayload = (values: ProjectMemberFormData) => {
        const rates = {
            role: values.role.trim(),
            hourly_cost_rate: values.hourly_cost_rate.trim() || null,
            hourly_bill_rate: values.hourly_bill_rate.trim() || null,
            is_active: values.is_active,
        };
        // Karyawan hanya dikirim saat tambah; backend menolak `employee_id` pada PUT.
        return isEdit
            ? rates
            : { employee_id: Number(values.employee_id), ...rates };
    };

    return (
        <ProjectSubEntityDialog
            projectUlid={projectUlid}
            open={open}
            onOpenChange={onOpenChange}
            entity={entity}
            resource="members"
            schema={schema}
            getDefaults={getDefaults}
            buildPayload={buildPayload}
        >
            <AsyncSelectField
                name="employee_id"
                url="/api/employees/options"
                disabled={isEdit}
                initialLabel={entity?.employee?.name}
                label={{
                    key: 'page.projects.member.employee',
                    fallback: 'Employee',
                }}
            />
            <InputField
                name="role"
                label={{ key: 'page.projects.member.role', fallback: 'Role' }}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <InputField
                    name="hourly_cost_rate"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.member.hourly_cost_rate',
                        fallback: 'Hourly cost rate',
                    }}
                />
                <InputField
                    name="hourly_bill_rate"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.member.hourly_bill_rate',
                        fallback: 'Hourly bill rate',
                    }}
                />
            </div>
            <SwitchField
                name="is_active"
                label={{
                    key: 'page.projects.member.is_active',
                    fallback: 'Active',
                }}
            />
        </ProjectSubEntityDialog>
    );
}
