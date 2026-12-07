'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { type CrudTabFormProps } from '@/components/common/CrudTabPanel';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import NameField from '@/components/common/NameField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type PublicHolidayItem,
    type PublicHolidayPayload,
} from '@/types/hr-attendance';
import { toDateInputValue } from '@/utils/date-format';
import { memo } from 'react';
import { useFormContext } from 'react-hook-form';
import { hrLabel } from './hr-attendance-helpers';
import {
    publicHolidayFormSchema,
    type PublicHolidayFormData,
} from './hr-attendance-schemas';

type Props = CrudTabFormProps<PublicHolidayItem, PublicHolidayPayload>;

/** Pengguna ber-scope cabang tidak boleh membuat libur nasional: default ke cabangnya sendiri. */
const getDefaults = (
    entity: PublicHolidayItem | null | undefined,
    canPickNational: boolean,
    ownBranchId: number | null,
): PublicHolidayFormData => ({
    holiday_date: toDateInputValue(entity?.holiday_date),
    name: entity?.name ?? '',
    is_national: entity ? entity.is_national : canPickNational,
    branch_id: entity?.branch_id
        ? String(entity.branch_id)
        : !entity && !canPickNational && ownBranchId
          ? String(ownBranchId)
          : '',
    is_cuti_bersama: entity?.is_cuti_bersama ?? false,
    notes: entity?.notes ?? '',
});

function BranchWhenNotNational({
    entity,
    canPickBranch,
}: Readonly<{
    entity?: PublicHolidayItem | null;
    canPickBranch: boolean;
}>) {
    const { watch } = useFormContext<PublicHolidayFormData>();
    if (watch('is_national')) return null;

    return (
        <AsyncSelectField
            name="branch_id"
            url="/api/branches"
            label={hrLabel('column.branch', 'Branch')}
            initialLabel={entity?.branch_name ?? undefined}
            disabled={!canPickBranch}
        />
    );
}

function PublicHolidayFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<Props>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const canPickNational = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const isEdit = Boolean(entity);
    const form = useEntityForm<PublicHolidayFormData, PublicHolidayItem>({
        schema: publicHolidayFormSchema,
        getDefaults: (item) => getDefaults(item, canPickNational, ownBranchId),
        entity,
    });
    const handleSave = (values: PublicHolidayFormData) => {
        onSubmit({
            holiday_date: values.holiday_date,
            name: values.name,
            branch_id: values.is_national ? null : Number(values.branch_id),
            is_cuti_bersama: values.is_cuti_bersama,
            notes: values.notes || null,
        });
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                isEdit
                    ? 'page.hr_attendance.holiday.edit_title'
                    : 'page.hr_attendance.holiday.add_title',
            )}
            onSubmit={handleSave}
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={isLoading}
        >
            <DatePickerField
                name="holiday_date"
                label={hrLabel('column.date', 'Date')}
            />
            <NameField name="name" label={hrLabel('column.name', 'Name')} />
            {canPickNational ? (
                <SwitchField
                    name="is_national"
                    label={hrLabel('holiday.is_national', 'National holiday')}
                />
            ) : null}
            <BranchWhenNotNational
                entity={entity}
                canPickBranch={canPickNational}
            />
            <SwitchField
                name="is_cuti_bersama"
                label={hrLabel('holiday.is_cuti_bersama', 'Joint leave')}
            />
            <TextareaField
                name="notes"
                label={hrLabel('form.notes', 'Notes')}
                rows={2}
            />
        </EntityForm>
    );
}

export const PublicHolidayFormDialog = memo<Props>(
    function PublicHolidayFormDialog(props) {
        const key = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );
        return <PublicHolidayFormInner key={key} {...props} />;
    },
);
