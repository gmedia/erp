'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type CashFlowForecastAdjustment,
    type ForecastScenario,
} from '@/types/cash-flow-forecast';
import { translateOr } from '@/utils/i18nFallback';
import {
    cashFlowForecastAdjustmentFormSchema,
    type CashFlowForecastAdjustmentFormData,
} from '@/utils/schemas';
import { memo } from 'react';
import {
    ADJUSTMENT_CATEGORIES,
    FORECAST_DIRECTIONS,
    FORECAST_SCENARIOS,
    forecastOptions,
} from './cashFlowForecastOptions';

interface CashFlowForecastAdjustmentFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CashFlowForecastAdjustment | null;
    onSubmit: (data: CashFlowForecastAdjustmentFormData) => void;
    isLoading?: boolean;
    /** Pengguna lintas cabang boleh membuat penyesuaian global (cabang kosong). */
    canPickGlobal: boolean;
    /** Cabang pengguna terbatas; dikunci pada formulir. */
    lockedBranchId: number | null;
    defaultScenario: ForecastScenario;
}

const FIELD = 'cash_flow_forecast.form';

const label = (key: string, fallback: string) => ({
    key: `${FIELD}.${key}`,
    fallback,
});

function getDefaults(
    entity: CashFlowForecastAdjustment | null | undefined,
    lockedBranchId: number | null,
    defaultScenario: ForecastScenario,
): CashFlowForecastAdjustmentFormData {
    if (!entity) {
        return {
            scenario: defaultScenario,
            direction: 'outflow',
            category: 'other',
            expected_date: '',
            amount: '',
            description: '',
            branch_id: lockedBranchId === null ? '' : String(lockedBranchId),
            is_active: true,
        };
    }

    return {
        scenario: entity.scenario,
        direction: entity.direction,
        category:
            entity.category as CashFlowForecastAdjustmentFormData['category'],
        expected_date: entity.expected_date,
        amount: entity.amount,
        description: entity.description,
        branch_id: entity.branch_id === null ? '' : String(entity.branch_id),
        is_active: entity.is_active,
    };
}

function AdjustmentFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    canPickGlobal,
    lockedBranchId,
    defaultScenario,
}: Readonly<CashFlowForecastAdjustmentFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<
        CashFlowForecastAdjustmentFormData,
        CashFlowForecastAdjustment
    >({
        schema: cashFlowForecastAdjustmentFormSchema,
        getDefaults: (item) =>
            getDefaults(item, lockedBranchId, defaultScenario),
        entity,
    });

    const title = entity
        ? translateOr(t, `${FIELD}.edit_title`, 'Edit Adjustment')
        : translateOr(t, `${FIELD}.add_title`, 'New Adjustment');

    return (
        <EntityForm<CashFlowForecastAdjustmentFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            submitLabel={t('common.save')}
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="scenario"
                    label={label('scenario', 'Scenario')}
                    options={forecastOptions('scenario', FORECAST_SCENARIOS)}
                />
                <SelectField
                    name="direction"
                    label={label('direction', 'Direction')}
                    options={forecastOptions('direction', FORECAST_DIRECTIONS)}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="category"
                    label={label('category', 'Category')}
                    options={forecastOptions('category', ADJUSTMENT_CATEGORIES)}
                />
                <DatePickerField
                    name="expected_date"
                    label={label('expected_date', 'Expected date')}
                />
            </div>
            <InputField
                name="amount"
                inputMode="decimal"
                label={label('amount', 'Amount (IDR)')}
                placeholder={label('amount_placeholder', 'e.g. 12500000')}
            />
            <InputField
                name="description"
                maxLength={255}
                label={label('description', 'Description')}
                placeholder={label(
                    'description_placeholder',
                    'e.g. Monthly income tax installment',
                )}
            />
            <AsyncSelectField
                name="branch_id"
                disabled={lockedBranchId !== null}
                label={label('branch', 'Branch')}
                url="/api/branches"
                initialLabel={entity?.branch?.name ?? undefined}
                placeholder={
                    canPickGlobal
                        ? label('branch_global', 'Global (all branches)')
                        : label('branch_placeholder', 'Select branch')
                }
            />
            <SwitchField
                name="is_active"
                label={label('is_active', 'Included in forecast')}
            />
        </EntityForm>
    );
}

export const CashFlowForecastAdjustmentFormDialog =
    memo<CashFlowForecastAdjustmentFormDialogProps>(
        function CashFlowForecastAdjustmentFormDialog(props) {
            // Kunci berganti setiap dialog dibuka ulang: formulir selalu bersih (bukan sisa input sebelumnya).
            const formKey = useFormOpenCycleKey(
                props.open,
                props.entity?.ulid ?? 'create',
            );

            return <AdjustmentFormInner key={formKey} {...props} />;
        },
    );
