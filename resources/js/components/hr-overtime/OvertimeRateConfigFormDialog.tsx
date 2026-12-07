'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import {
    OVERTIME_DAY_TYPE_OPTIONS,
    type OvertimeRateConfigItem,
} from './hr-overtime-helpers';
import {
    overtimeRateConfigFormSchema,
    type OvertimeRateConfigFormData,
} from './hr-overtime-schemas';
import { useOvertimeFormDialog } from './useOvertimeFormDialog';
import {
    OVERTIME_RATE_API_ENDPOINT,
    OVERTIME_RATE_QUERY_KEY,
} from './useOvertimeRateConfigs';

interface OvertimeRateConfigFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: OvertimeRateConfigItem | null;
}

const getDefaults = (
    entity?: OvertimeRateConfigItem | null,
): OvertimeRateConfigFormData => ({
    day_type: entity?.day_type ?? 'workday',
    hour_tier_from: entity ? String(entity.hour_tier_from) : '1',
    hour_tier_to:
        entity?.hour_tier_to !== null && entity?.hour_tier_to !== undefined
            ? String(entity.hour_tier_to)
            : '',
    multiplier: entity?.multiplier ?? '',
    hourly_divisor: entity ? String(entity.hourly_divisor) : '173',
    effective_from: toDateInputValue(entity?.effective_from),
    effective_to: toDateInputValue(entity?.effective_to),
    is_active: entity?.is_active ?? true,
});

export function OvertimeRateConfigFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<OvertimeRateConfigFormDialogProps>) {
    const form = useEntityForm<
        OvertimeRateConfigFormData,
        OvertimeRateConfigItem
    >({
        schema: overtimeRateConfigFormSchema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useOvertimeFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: OVERTIME_RATE_QUERY_KEY,
        saveFailedKey: 'page.hr_overtime.rate.save_failed',
        addTitleKey: 'page.hr_overtime.rate.form.add_title',
        editTitleKey: 'page.hr_overtime.rate.form.edit_title',
    });

    const handleSave = (values: OvertimeRateConfigFormData) => {
        const payload = {
            day_type: values.day_type,
            hour_tier_from: Number(values.hour_tier_from),
            hour_tier_to: values.hour_tier_to
                ? Number(values.hour_tier_to)
                : null,
            multiplier: values.multiplier,
            hourly_divisor: Number(values.hourly_divisor),
            effective_from: values.effective_from,
            effective_to: values.effective_to || null,
            is_active: values.is_active,
        };

        return save(() =>
            isEdit && entity
                ? axiosInstance.put(
                      `${OVERTIME_RATE_API_ENDPOINT}/${entity.ulid}`,
                      payload,
                  )
                : axiosInstance.post(OVERTIME_RATE_API_ENDPOINT, payload),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            <SelectField
                name="day_type"
                label={{
                    key: 'page.hr_overtime.column.day_type',
                    fallback: 'Day Type',
                }}
                options={[...OVERTIME_DAY_TYPE_OPTIONS]}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="hour_tier_from"
                    inputMode="numeric"
                    label={{
                        key: 'page.hr_overtime.rate.tier_from',
                        fallback: 'Tier from (hour)',
                    }}
                />
                <InputField
                    name="hour_tier_to"
                    inputMode="numeric"
                    label={{
                        key: 'page.hr_overtime.rate.tier_to',
                        fallback: 'Tier to (hour, empty = open)',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="multiplier"
                    inputMode="decimal"
                    label={{
                        key: 'page.hr_overtime.rate.multiplier',
                        fallback: 'Multiplier',
                    }}
                />
                <InputField
                    name="hourly_divisor"
                    inputMode="numeric"
                    label={{
                        key: 'page.hr_overtime.rate.hourly_divisor',
                        fallback: 'Hourly Divisor',
                    }}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <DatePickerField
                    name="effective_from"
                    label={{
                        key: 'page.hr_overtime.rate.effective_from',
                        fallback: 'Effective From',
                    }}
                />
                <DatePickerField
                    name="effective_to"
                    label={{
                        key: 'page.hr_overtime.rate.effective_to',
                        fallback: 'Effective To',
                    }}
                />
            </div>
            <SwitchField
                name="is_active"
                label={{
                    key: 'page.hr_overtime.rate.is_active',
                    fallback: 'Active',
                }}
            />
        </EntityForm>
    );
}
