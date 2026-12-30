'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { HrPayrollEntityForm } from '@/components/hr-payroll/HrPayrollEntityForm';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type PayrollRun, type PayrollRunFormData } from '@/types/hr-payroll';
import { payrollRunFormSchema } from '@/utils/hr-payroll-schemas';
import { useWatch } from 'react-hook-form';

interface PayrollRunFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: PayrollRun | null;
    onSubmit: (data: PayrollRunFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

const RUN_TYPES = ['regular', 'thr', 'bonus', 'off_cycle'];
const MONTHS = Array.from({ length: 12 }, (_, index) => String(index + 1));
const LOCKED_ON_EDIT = [
    'branch_id',
    'period_year',
    'period_month',
    'run_type',
    'holiday_date',
];

function PayrollRunFields({
    isEdit,
    entity,
    lockedBranchId,
}: Readonly<{
    isEdit: boolean;
    entity?: PayrollRun | null;
    lockedBranchId: number | null;
}>) {
    const { t } = useTranslation();
    const prefix = 'form_fields.payroll_runs';
    const isThr = useWatch<PayrollRunFormData>({ name: 'run_type' }) === 'thr';

    return (
        <>
            {lockedBranchId === null ? (
                <AsyncSelectField<NamedOption>
                    name="branch_id"
                    label={t(`${prefix}.branch`)}
                    url="/api/branches"
                    placeholder={t(`${prefix}.branch_placeholder`)}
                    labelFn={(item) => String(item.name ?? item.id)}
                    initialLabel={entity?.branch?.name}
                    disabled={isEdit}
                />
            ) : (
                <p className="text-sm text-muted-foreground">
                    {t(`${prefix}.own_branch`)}
                </p>
            )}
            <div className="grid grid-cols-2 gap-3">
                <InputField
                    name="period_year"
                    label={t(`${prefix}.period_year`)}
                    inputMode="numeric"
                    disabled={isEdit}
                />
                <SelectField
                    name="period_month"
                    label={t(`${prefix}.period_month`)}
                    disabled={isEdit}
                    options={MONTHS.map((value) => ({
                        value,
                        label: t(`tax_period.month_${value}`),
                    }))}
                />
            </div>
            <SelectField
                name="run_type"
                label={t(`${prefix}.run_type`)}
                disabled={isEdit}
                options={RUN_TYPES.map((value) => ({
                    value,
                    label: t(`${prefix}.type_${value}`),
                }))}
            />
            {isThr && (
                <div className="space-y-1.5">
                    <DatePickerField
                        name="holiday_date"
                        label={t('hr.payroll_run_holiday_date')}
                        locked={isEdit}
                    />
                    <p className="text-sm text-muted-foreground">
                        {t('hr.payroll_run_holiday_date_help')}
                    </p>
                </div>
            )}
            <TextareaField name="notes" label={t(`${prefix}.notes`)} />
        </>
    );
}

export function PayrollRunForm(props: Readonly<PayrollRunFormProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();

    const canPickBranch = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId =
        !canPickBranch && ownBranchId !== null ? ownBranchId : null;

    const getDefaults = (entity?: PayrollRun | null): PayrollRunFormData => ({
        branch_id: entity
            ? String(entity.branch_id)
            : lockedBranchId === null
              ? ''
              : String(lockedBranchId),
        period_year: String(entity?.period_year ?? new Date().getFullYear()),
        period_month: String(entity?.period_month ?? new Date().getMonth() + 1),
        run_type: entity?.run_type ?? 'regular',
        holiday_date: entity?.holiday_date ?? '',
        notes: entity?.notes ?? '',
    });

    return (
        <HrPayrollEntityForm<PayrollRunFormData, PayrollRun>
            key={props.open ? (props.entity?.ulid ?? 'new') : 'closed'}
            {...props}
            onSubmit={(data) =>
                props.onSubmit(
                    data.run_type === 'thr'
                        ? data
                        : { ...data, holiday_date: '' },
                )
            }
            schema={payrollRunFormSchema}
            getDefaults={getDefaults}
            addTitle={t('form_fields.payroll_runs.add_title')}
            editTitle={t('form_fields.payroll_runs.edit_title')}
            lockedOnEdit={LOCKED_ON_EDIT}
        >
            {(isEdit) => (
                <PayrollRunFields
                    isEdit={isEdit}
                    entity={props.entity}
                    lockedBranchId={lockedBranchId}
                />
            )}
        </HrPayrollEntityForm>
    );
}
