'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import type { MrpRunItem } from '@/types/manufacturing-mrp';
import { toDateInputValue } from '@/utils/date-format';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { addMonths } from 'date-fns';
import { memo, useState } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';
import { toast } from 'sonner';
import { MRP_API_ENDPOINT, MRP_RUNS_QUERY_KEY } from './mrp-helpers';
import { mrpRunFormSchema, type MrpRunFormData } from './mrp-schemas';

interface MrpRunFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Dipanggil dengan ULID run baru agar halaman langsung memilihnya. */
    onCreated: (run: MrpRunItem) => void;
}

const warehouseLabel = (item: { code: string; name: string }) =>
    `${item.code} - ${item.name}`;

function getDefaults(): MrpRunFormData {
    return {
        horizon_date: toDateInputValue(addMonths(new Date(), 1)),
        branch_id: '',
        warehouse_id: '',
        notes: '',
    };
}

function buildPayload(values: MrpRunFormData) {
    return {
        horizon_date: values.horizon_date,
        ...(values.branch_id ? { branch_id: Number(values.branch_id) } : {}),
        ...(values.warehouse_id
            ? { warehouse_id: Number(values.warehouse_id) }
            : {}),
        ...(values.notes.trim() ? { notes: values.notes.trim() } : {}),
    };
}

/** Gudang dibatasi ke cabang terpilih; mengganti cabang mengosongkan gudang. */
function ScopeFields({
    canPickBranch,
    canPickWarehouse,
}: Readonly<{ canPickBranch: boolean; canPickWarehouse: boolean }>) {
    const { control, setValue } = useFormContext<MrpRunFormData>();
    const branchId = useWatch({ control, name: 'branch_id' });

    return (
        <>
            {canPickBranch ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    label={{
                        key: 'page.mrp.form.branch',
                        fallback: 'Branch (optional)',
                    }}
                    placeholder={{
                        key: 'page.mrp.form.all_branches',
                        fallback: 'All branches',
                    }}
                    onItemSelect={() =>
                        setValue('warehouse_id', '', { shouldDirty: true })
                    }
                />
            ) : null}
            {canPickWarehouse ? (
                <AsyncSelectField<{ code: string; name: string }>
                    key={`warehouse-${branchId}`}
                    name="warehouse_id"
                    url={
                        branchId
                            ? `/api/warehouses?branch_id=${branchId}`
                            : '/api/warehouses'
                    }
                    labelFn={warehouseLabel}
                    label={{
                        key: 'page.mrp.form.warehouse',
                        fallback: 'Warehouse (optional)',
                    }}
                    placeholder={{
                        key: 'page.mrp.form.all_warehouses',
                        fallback: 'All warehouses',
                    }}
                />
            ) : null}
        </>
    );
}

function MrpRunFormInner({
    open,
    onOpenChange,
    onCreated,
}: Readonly<MrpRunFormDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const [apiError, setApiError] = useState<string | null>(null);
    const form = useEntityForm<MrpRunFormData>({
        schema: mrpRunFormSchema,
        getDefaults,
    });

    const handleSave = async (values: MrpRunFormData) => {
        setSaving(true);
        setApiError(null);
        try {
            const response = await axiosInstance.post(
                MRP_API_ENDPOINT,
                buildPayload(values),
            );
            await queryClient.invalidateQueries({
                queryKey: MRP_RUNS_QUERY_KEY,
            });
            toast.success(t('page.mrp.toast.run_success'));
            onCreated(response.data?.data as MrpRunItem);
            onOpenChange(false);
        } catch (error: unknown) {
            setApiError(parseApiError(error).message);
            for (const [field, message] of Object.entries(
                mapFirstValidationErrors(error),
            )) {
                form.setError(field as keyof MrpRunFormData, { message });
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.mrp.form.title')}
            submitLabel={t('page.mrp.form.submit')}
            isLoading={saving}
            onSubmit={handleSave}
        >
            {apiError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="mrp-run-form-error"
                >
                    <AlertDescription>{apiError}</AlertDescription>
                </Alert>
            ) : null}
            <p className="text-sm text-muted-foreground">
                {t('page.mrp.form.description')}
            </p>
            <DatePickerField
                name="horizon_date"
                label={{
                    key: 'page.mrp.form.horizon_date',
                    fallback: 'Planning Horizon',
                }}
            />
            <ScopeFields
                canPickBranch={can('view_all_branches') && can('branch')}
                canPickWarehouse={can('warehouse')}
            />
            <TextareaField
                name="notes"
                label={{ key: 'page.mrp.form.notes', fallback: 'Notes' }}
            />
        </EntityForm>
    );
}

/** Dialog jalankan MRP; dipasang ulang tiap dibuka agar state dan galat inline bersih. */
export const MrpRunFormDialog = memo<MrpRunFormDialogProps>(
    function MrpRunFormDialog(props) {
        return (
            <MrpRunFormInner key={props.open ? 'open' : 'closed'} {...props} />
        );
    },
);
