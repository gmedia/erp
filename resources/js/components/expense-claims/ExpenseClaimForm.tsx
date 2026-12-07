'use client';

import { memo, useEffect, useMemo, useState } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { TextareaField } from '@/components/common/TextareaField';
import {
    emptyExpenseLine,
    ExpenseClaimLinesEditor,
    expenseClaimTotal,
} from '@/components/expense-claims/ExpenseClaimLinesEditor';
import { CurrencySelectField } from '@/components/fx/CurrencySelectField';
import { FormFxPreview } from '@/components/treasury/TreasuryFxPreview';
import { useEmployeeLookupUrl } from '@/components/treasury/useEmployeeLookupUrl';
import { useResetFormOnOpen } from '@/components/treasury/useResetFormOnOpen';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type CashAdvance,
    type ExpenseClaim,
    type ExpenseClaimFormData,
} from '@/types/treasury';
import {
    advanceRemaining,
    formatTreasuryAmount,
    optionalRate,
    todayIso,
} from '@/utils/treasury-helpers';
import { createExpenseClaimFormSchema } from '@/utils/treasury-schemas';

interface ExpenseClaimFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ExpenseClaim | null;
    viaEss?: boolean;
    onSubmit: (payload: object) => void;
    isLoading?: boolean;
}

type EmployeeOption = { id: number } & Record<string, string | number>;

const emptyForm = (): ExpenseClaimFormData => ({
    employee_id: '',
    cash_advance_id: '',
    claim_date: todayIso(),
    currency: 'IDR',
    exchange_rate: '',
    notes: '',
    lines: [emptyExpenseLine()],
});

const getDefaults = (): ExpenseClaimFormData => emptyForm();

const SETTLABLE = 'disbursed,partially_settled';

/**
 * Pilihan uang muka yang diselesaikan: hanya milik karyawan terpilih yang sudah dicairkan.
 * Memilih uang muka mengunci mata uang klaim ke mata uang uang muka dan menampilkan sisanya.
 */
function CashAdvanceField({
    viaEss,
    onSelect,
}: Readonly<{
    viaEss: boolean;
    onSelect: (advance: CashAdvance | null) => void;
}>) {
    const { t } = useTranslation();
    const { control, setValue } = useFormContext<ExpenseClaimFormData>();
    const employeeId = useWatch({ control, name: 'employee_id' });
    const cashAdvanceId = useWatch({ control, name: 'cash_advance_id' });
    const url = viaEss
        ? `/api/ess/cash-advances?status=${SETTLABLE}`
        : `/api/cash-advances?status=${SETTLABLE}&employee_id=${employeeId}`;

    // Mengganti karyawan membatalkan uang muka yang sudah dipilih (milik karyawan lain).
    useEffect(() => {
        setValue('cash_advance_id', '');
        onSelect(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [employeeId]);

    if (!viaEss && employeeId === '') {
        return null;
    }

    // Kembali ke klaim mandiri tanpa menutup modal: kosongkan uang muka (mata uang kembali dapat dipilih).
    const clearAdvance = () => {
        setValue('cash_advance_id', '', { shouldValidate: true });
        onSelect(null);
    };

    return (
        <AsyncSelectField<CashAdvance>
            key={url}
            name="cash_advance_id"
            label={t('form_fields.expense_claims.cash_advance')}
            url={url}
            placeholder={t(
                'form_fields.expense_claims.cash_advance_placeholder',
            )}
            labelFn={(item) =>
                `${item.advance_number} - ${item.currency} ${advanceRemaining(item)}`
            }
            onItemSelect={(item) => {
                onSelect(item);
                setValue('currency', item.currency, { shouldValidate: true });
            }}
        >
            {cashAdvanceId !== '' && (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    data-testid="cash-advance-clear"
                    onClick={clearAdvance}
                >
                    {t('form_fields.expense_claims.cash_advance_clear')}
                </Button>
            )}
        </AsyncSelectField>
    );
}

function ExpenseClaimFormBody({
    viaEss,
    advance,
    onAdvanceSelect,
}: Readonly<{
    viaEss: boolean;
    advance: CashAdvance | null;
    onAdvanceSelect: (advance: CashAdvance | null) => void;
}>) {
    const { t } = useTranslation();
    const { control } = useFormContext<ExpenseClaimFormData>();
    const employeesUrl = useEmployeeLookupUrl();
    const lines = useWatch({ control, name: 'lines' });
    const total = expenseClaimTotal(lines ?? []);

    return (
        <>
            {!viaEss && (
                <AsyncSelectField<EmployeeOption>
                    name="employee_id"
                    label={t('form_fields.expense_claims.employee')}
                    url={employeesUrl}
                    placeholder={t(
                        'form_fields.expense_claims.employee_placeholder',
                    )}
                    labelFn={(item) => String(item.name ?? item.id)}
                />
            )}
            <CashAdvanceField viaEss={viaEss} onSelect={onAdvanceSelect} />
            {advance && (
                <p
                    data-testid="cash-advance-remaining"
                    className="rounded-md bg-muted/40 p-2 text-sm"
                >
                    {t('form_fields.expense_claims.advance_remaining', {
                        remaining: formatTreasuryAmount(
                            advanceRemaining(advance),
                            advance.currency,
                        ),
                    })}
                </p>
            )}
            <DatePickerField
                name="claim_date"
                label={t('form_fields.expense_claims.claim_date')}
            />
            <CurrencySelectField
                control={control}
                currencyName="currency"
                rateName="exchange_rate"
                currencyDisabled={advance !== null}
            />
            <FormFxPreview
                currencyName="currency"
                dateName="claim_date"
                rateName="exchange_rate"
                amount={total}
            />
            <TextareaField
                name="notes"
                label={t('form_fields.expense_claims.notes')}
                placeholder={t('form_fields.expense_claims.notes_placeholder')}
            />
            <ExpenseClaimLinesEditor />
        </>
    );
}

function ExpenseClaimFormInner({
    open,
    onOpenChange,
    viaEss = false,
    onSubmit,
    isLoading = false,
}: Readonly<ExpenseClaimFormProps>) {
    const { t } = useTranslation();
    const [advance, setAdvance] = useState<CashAdvance | null>(null);
    const schema = useMemo(
        () => createExpenseClaimFormSchema(!viaEss),
        [viaEss],
    );
    const form = useEntityForm<ExpenseClaimFormData, ExpenseClaim>({
        schema,
        getDefaults,
        entity: null,
    });
    useResetFormOnOpen(form, open, emptyForm());

    useEffect(() => {
        if (!open) {
            setAdvance(null);
        }
    }, [open]);

    const handleSubmit = (data: ExpenseClaimFormData) => {
        const { employee_id, cash_advance_id, exchange_rate, lines, ...rest } =
            data;

        onSubmit({
            ...rest,
            notes: rest.notes === '' ? undefined : rest.notes,
            ...(viaEss ? {} : { employee_id: Number(employee_id) }),
            ...(cash_advance_id === ''
                ? {}
                : { cash_advance_id: Number(cash_advance_id) }),
            ...optionalRate(data.currency, exchange_rate),
            lines: lines.map((line) => ({
                expense_category_id: Number(line.expense_category_id),
                expense_date: line.expense_date,
                description: line.description,
                amount: line.amount,
                ...(line.receipt_upload
                    ? { receipt_upload_id: line.receipt_upload.uploadId }
                    : {}),
            })),
        });
    };

    return (
        <EntityForm<ExpenseClaimFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.expense_claims.add_title')}
            submitLabel={t('common.add')}
            onSubmit={handleSubmit}
            isLoading={isLoading}
            className="sm:max-w-3xl"
        >
            <ExpenseClaimFormBody
                viaEss={viaEss}
                advance={advance}
                onAdvanceSelect={setAdvance}
            />
        </EntityForm>
    );
}

export const ExpenseClaimForm = memo<ExpenseClaimFormProps>(
    function ExpenseClaimForm(props) {
        return <ExpenseClaimFormInner {...props} />;
    },
);
