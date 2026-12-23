'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import { toDateInputValue } from '@/utils/date-format';
import { useEffect, useMemo, useRef } from 'react';
import { useFormContext } from 'react-hook-form';
import { ProjectAttachmentField } from './ProjectAttachmentField';
import {
    blankToNull,
    createProjectFormSchema,
    idOrNull,
    type ProjectFormData,
} from './project-schemas';
import {
    PROJECT_BILLING_OPTIONS,
    PROJECT_STATUS_OPTIONS,
    type ProjectItem,
} from './project-types';

interface ProjectFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah, nilai = ubah. */
    entity: ProjectItem | null;
    isLoading: boolean;
    onSubmit: (payload: Record<string, unknown>) => void;
}

const getDefaults = (entity?: ProjectItem | null): ProjectFormData => ({
    branch_id: entity?.branch ? String(entity.branch.id) : '',
    name: entity?.name ?? '',
    description: entity?.description ?? '',
    billing_type: entity?.billing_type ?? 'fixed_price',
    status: entity?.status ?? 'draft',
    customer_id: entity?.customer ? String(entity.customer.id) : '',
    project_manager_id: entity?.project_manager
        ? String(entity.project_manager.id)
        : '',
    currency_id: entity?.currency ? String(entity.currency.id) : '',
    contract_value: entity ? String(Number(entity.contract_value)) : '',
    budget_amount: entity ? String(Number(entity.budget_amount)) : '',
    start_date: toDateInputValue(entity?.start_date),
    target_end_date: toDateInputValue(entity?.target_end_date),
    attachment_upload_id: '',
});

/** Pelanggan dibatasi ke cabang proyek (backend menolak pelanggan lintas cabang). */
function CustomerField({
    entity,
    lockedBranchId,
}: Readonly<{ entity: ProjectItem | null; lockedBranchId: string | null }>) {
    const { watch, setValue } = useFormContext<ProjectFormData>();
    const watchedBranchId = watch('branch_id');
    const branchId = lockedBranchId ?? watchedBranchId;
    const isEdit = entity !== null;
    const prevBranchId = useRef(watchedBranchId);

    useEffect(() => {
        // Ganti cabang saat tambah: pelanggan cabang lama tidak valid lagi.
        // Mode ubah tidak pernah menyentuh pelanggan awal proyek.
        if (
            !isEdit &&
            prevBranchId.current !== '' &&
            prevBranchId.current !== watchedBranchId
        ) {
            setValue('customer_id', '', { shouldDirty: true });
        }
        prevBranchId.current = watchedBranchId;
    }, [isEdit, watchedBranchId, setValue]);

    const url = /^[1-9]\d*$/.test(branchId)
        ? `/api/customers?branch_id=${branchId}`
        : '/api/customers';

    return (
        <AsyncSelectField
            key={url}
            name="customer_id"
            url={url}
            initialLabel={entity?.customer?.name}
            label={{
                key: 'page.projects.form.customer',
                fallback: 'Customer',
            }}
        />
    );
}

function AttachmentSlot({
    existingPath,
}: Readonly<{ existingPath: string | null }>) {
    const { setValue } = useFormContext<ProjectFormData>();

    return (
        <ProjectAttachmentField
            existingPath={existingPath}
            onTokenChange={(uploadId) =>
                setValue('attachment_upload_id', uploadId, {
                    shouldDirty: true,
                })
            }
        />
    );
}

export function ProjectFormDialog({
    open,
    onOpenChange,
    entity,
    isLoading,
    onSubmit,
}: Readonly<ProjectFormDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const isEdit = entity !== null;
    const canPickGlobal = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId =
        !canPickGlobal && ownBranchId !== null ? String(ownBranchId) : null;
    const showBranchField = !isEdit && lockedBranchId === null;

    const schema = useMemo(
        () => createProjectFormSchema(showBranchField),
        [showBranchField],
    );
    const form = useEntityForm<ProjectFormData, ProjectItem>({
        schema,
        getDefaults,
        entity,
    });

    // Reset tiap dialog dibuka: buang input lama dan token unggah yang sudah terpakai.
    useEffect(() => {
        if (open) {
            form.reset(getDefaults(entity));
        }
    }, [open, entity, form]);

    const handleSave = (values: ProjectFormData) => {
        const payload: Record<string, unknown> = {
            name: values.name.trim(),
            description: blankToNull(values.description),
            billing_type: values.billing_type,
            status: values.status,
            customer_id: idOrNull(values.customer_id),
            project_manager_id: idOrNull(values.project_manager_id),
            currency_id: idOrNull(values.currency_id),
            contract_value: blankToNull(values.contract_value),
            budget_amount: blankToNull(values.budget_amount),
            start_date: blankToNull(values.start_date),
            target_end_date: blankToNull(values.target_end_date),
        };

        if (values.attachment_upload_id !== '') {
            payload.attachment_upload_id = values.attachment_upload_id;
        }

        if (!isEdit) {
            // Cabang hanya dikirim saat tambah; backend menolak `branch_id` pada PUT.
            payload.branch_id = Number(lockedBranchId ?? values.branch_id);
        }

        onSubmit(payload);
    };

    return (
        <EntityForm
            form={form}
            onSubmit={handleSave}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('page.projects.form.edit_title')
                    : t('page.projects.form.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={isLoading}
            className="sm:max-w-[720px]"
        >
            {showBranchField ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    label={{
                        key: 'page.projects.form.branch',
                        fallback: 'Branch',
                    }}
                />
            ) : null}
            <InputField
                name="name"
                label={{ key: 'page.projects.form.name', fallback: 'Name' }}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <SelectField
                    name="billing_type"
                    label={{
                        key: 'page.projects.form.billing_type',
                        fallback: 'Billing type',
                    }}
                    options={PROJECT_BILLING_OPTIONS}
                />
                <SelectField
                    name="status"
                    label={{
                        key: 'page.projects.form.status',
                        fallback: 'Status',
                    }}
                    options={PROJECT_STATUS_OPTIONS}
                />
            </div>
            <CustomerField entity={entity} lockedBranchId={lockedBranchId} />
            <div className="grid gap-3 sm:grid-cols-2">
                <AsyncSelectField
                    name="project_manager_id"
                    url="/api/employees/options"
                    initialLabel={entity?.project_manager?.name}
                    label={{
                        key: 'page.projects.form.project_manager',
                        fallback: 'Project manager',
                    }}
                />
                <AsyncSelectField
                    name="currency_id"
                    url="/api/currencies"
                    initialLabel={entity?.currency?.code}
                    labelFn={(item) => String(item.code ?? item.id)}
                    label={{
                        key: 'page.projects.form.currency',
                        fallback: 'Currency',
                    }}
                />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <InputField
                    name="contract_value"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.form.contract_value',
                        fallback: 'Contract value',
                    }}
                />
                <InputField
                    name="budget_amount"
                    inputMode="decimal"
                    label={{
                        key: 'page.projects.form.budget_amount',
                        fallback: 'Budget',
                    }}
                />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <DatePickerField
                    name="start_date"
                    label={{
                        key: 'page.projects.form.start_date',
                        fallback: 'Start date',
                    }}
                />
                <DatePickerField
                    name="target_end_date"
                    label={{
                        key: 'page.projects.form.target_end_date',
                        fallback: 'Target end date',
                    }}
                />
            </div>
            <TextareaField
                name="description"
                label={{
                    key: 'page.projects.form.description',
                    fallback: 'Description',
                }}
            />
            <AttachmentSlot
                key={`${entity?.ulid ?? 'new'}-${open}`}
                existingPath={entity?.attachment_path ?? null}
            />
        </EntityForm>
    );
}
