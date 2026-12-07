'use client';

import { memo, useMemo } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { CurrencySelectField } from '@/components/fx/CurrencySelectField';
import { FormFxPreview } from '@/components/treasury/TreasuryFxPreview';
import { useEmployeeLookupUrl } from '@/components/treasury/useEmployeeLookupUrl';
import { useResetFormOnOpen } from '@/components/treasury/useResetFormOnOpen';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type CashAdvance, type CashAdvanceFormData } from '@/types/treasury';
import { optionalRate, todayIso } from '@/utils/treasury-helpers';
import { createCashAdvanceFormSchema } from '@/utils/treasury-schemas';

interface CashAdvanceFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CashAdvance | null;
    /** Formulir ESS: karyawan diturunkan backend dari profil login (tanpa pemilih karyawan). */
    viaEss?: boolean;
    onSubmit: (payload: object) => void;
    isLoading?: boolean;
}

type EmployeeOption = { id: number } & Record<string, string | number>;

const emptyForm = (): CashAdvanceFormData => ({
    employee_id: '',
    request_date: todayIso(),
    needed_date: '',
    currency: 'IDR',
    exchange_rate: '',
    amount: '',
    purpose: '',
});

function getDefaults(entity?: CashAdvance | null): CashAdvanceFormData {
    if (!entity) {
        return emptyForm();
    }

    return {
        employee_id: entity.employee ? String(entity.employee.id) : '',
        request_date: entity.request_date,
        needed_date: entity.needed_date ?? '',
        currency: entity.currency,
        exchange_rate: entity.currency === 'IDR' ? '' : entity.exchange_rate,
        amount: entity.amount,
        purpose: entity.purpose,
    };
}

function CashAdvanceFormInner({
    open,
    onOpenChange,
    entity,
    viaEss = false,
    onSubmit,
    isLoading = false,
}: Readonly<CashAdvanceFormProps>) {
    const { t } = useTranslation();
    const isEdit = entity !== null && entity !== undefined;
    const employeesUrl = useEmployeeLookupUrl();
    const schema = useMemo(
        () => createCashAdvanceFormSchema(!viaEss && !isEdit),
        [viaEss, isEdit],
    );
    const form = useEntityForm<CashAdvanceFormData, CashAdvance>({
        schema,
        getDefaults,
        entity,
    });
    useResetFormOnOpen(form, open, getDefaults(entity));

    // Karyawan tidak dapat diubah (backend menolak `employee_id` pada PUT); ESS tidak mengirimnya.
    // `needed_date: null` mengosongkan tanggal pada PUT dan diterima (nullable) pada POST.
    const handleSubmit = (data: CashAdvanceFormData) => {
        const { employee_id, exchange_rate, needed_date, ...rest } = data;

        onSubmit({
            ...rest,
            needed_date: needed_date === '' ? null : needed_date,
            ...optionalRate(data.currency, exchange_rate, isEdit),
            ...(isEdit || viaEss ? {} : { employee_id }),
        });
    };

    return (
        <EntityForm<CashAdvanceFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('page.cash_advances.edit_title')
                    : t('page.cash_advances.add_title')
            }
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            {!isEdit && !viaEss && (
                <AsyncSelectField<EmployeeOption>
                    name="employee_id"
                    label={t('form_fields.cash_advances.employee')}
                    url={employeesUrl}
                    placeholder={t(
                        'form_fields.cash_advances.employee_placeholder',
                    )}
                    labelFn={(item) => String(item.name ?? item.id)}
                />
            )}
            <DatePickerField
                name="request_date"
                label={t('form_fields.cash_advances.request_date')}
            />
            <DatePickerField
                name="needed_date"
                label={t('form_fields.cash_advances.needed_date')}
            />
            <CurrencySelectField
                control={form.control}
                currencyName="currency"
                rateName="exchange_rate"
            />
            <InputField
                name="amount"
                label={t('form_fields.cash_advances.amount')}
                inputMode="decimal"
            />
            <FormFxPreview
                currencyName="currency"
                dateName="request_date"
                rateName="exchange_rate"
                amountName="amount"
            />
            <TextareaField
                name="purpose"
                label={t('form_fields.cash_advances.purpose')}
                placeholder={t('form_fields.cash_advances.purpose_placeholder')}
            />
        </EntityForm>
    );
}

export const CashAdvanceForm = memo<CashAdvanceFormProps>(
    function CashAdvanceForm(props) {
        return <CashAdvanceFormInner {...props} />;
    },
);
