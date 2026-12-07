'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { PageBanner } from '@/components/common/PageBanner';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useEffect, useMemo, useState } from 'react';
import {
    extractApiErrorMessage,
    useProjectChildMutations,
} from './project-mutations';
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
    const { t } = useTranslation();
    const { save } = useProjectChildMutations(projectUlid, 'members');
    const [apiError, setApiError] = useState<string | null>(null);
    const isEdit = entity !== null;
    const schema = useMemo(
        () => createProjectMemberFormSchema(!isEdit),
        [isEdit],
    );
    const form = useEntityForm<ProjectMemberFormData, ProjectMemberItem>({
        schema,
        getDefaults,
        entity,
    });

    useEffect(() => {
        if (open) {
            setApiError(null);
            form.reset(getDefaults(entity));
        }
    }, [open, entity, form]);

    const handleSave = async (values: ProjectMemberFormData) => {
        setApiError(null);
        const rates = {
            role: values.role.trim(),
            hourly_cost_rate: values.hourly_cost_rate.trim() || null,
            hourly_bill_rate: values.hourly_bill_rate.trim() || null,
            is_active: values.is_active,
        };
        // Karyawan hanya dikirim saat tambah; backend menolak `employee_id` pada PUT.
        const payload = isEdit
            ? rates
            : { employee_id: Number(values.employee_id), ...rates };

        try {
            await save.mutateAsync({ ulid: entity?.ulid, payload });
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(
                extractApiErrorMessage(error) ??
                    t('page.projects.member.save_failed'),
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
                    ? t('page.projects.member.edit_title')
                    : t('page.projects.member.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={save.isPending}
        >
            {apiError ? (
                <div role="alert">
                    <PageBanner
                        tone="destructive"
                        title={t('page.projects.member.error_title')}
                    >
                        {apiError}
                    </PageBanner>
                </div>
            ) : null}
            <AsyncSelectField
                name="employee_id"
                url="/api/employees"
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
        </EntityForm>
    );
}
