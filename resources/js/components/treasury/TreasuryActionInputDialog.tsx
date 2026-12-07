'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { TreasuryActionFormDialog } from '@/components/treasury/TreasuryActionFormDialog';
import { FormFxPreview } from '@/components/treasury/TreasuryFxPreview';
import { useTranslation } from '@/contexts/i18n-context';
import { settlementRateDefault, todayIso } from '@/utils/treasury-helpers';
import {
    cashAdvanceDisburseSchema,
    cashAdvanceReturnExcessSchema,
    expenseClaimPaySchema,
} from '@/utils/treasury-schemas';

export type TreasuryInputKind = 'disburse' | 'return_excess' | 'pay';

interface TreasuryInputValues {
    payment_account_id: string;
    bank_account_id: string;
    amount: string;
    exchange_rate: string;
    entry_date: string;
}

interface TreasuryActionInputDialogProps {
    kind: TreasuryInputKind;
    title: string;
    submitLabel: string;
    currency: string;
    /** Kurs dokumen (R1): nilai awal kurs penyelesaian mata uang asing. */
    documentRate: string;
    /** Sisa yang dapat dikembalikan (hanya `return_excess`). */
    remaining?: string;
    isProcessing: boolean;
    onSubmit: (body: object) => Promise<boolean>;
    onClose: () => void;
    onSuccess: () => void;
}

type AccountOption = { id: number } & Record<string, string | number>;

const SCHEMAS = {
    disburse: cashAdvanceDisburseSchema,
    return_excess: cashAdvanceReturnExcessSchema,
    pay: expenseClaimPaySchema,
} as const;

const ACCOUNT_FIELD = {
    disburse: 'payment_account_id',
    pay: 'bank_account_id',
} as const;

/**
 * Dialog masukan aksi Treasury yang butuh data: pencairan uang muka (akun pembayaran),
 * pengembalian sisa (nominal, kurs R2, tanggal), dan pembayaran klaim (akun bank, kurs R2, tanggal).
 * Kurs R2 wajib eksplisit; pratinjau menampilkan perkiraan nilai IDR untuk mata uang asing.
 */
export function TreasuryActionInputDialog({
    kind,
    title,
    submitLabel,
    currency,
    documentRate,
    remaining,
    isProcessing,
    onSubmit,
    onClose,
    onSuccess,
}: Readonly<TreasuryActionInputDialogProps>) {
    const { t } = useTranslation();
    const accountField = kind === 'return_excess' ? null : ACCOUNT_FIELD[kind];
    const needsRate = kind !== 'disburse';

    const defaults: TreasuryInputValues = {
        payment_account_id: '',
        bank_account_id: '',
        amount: remaining ?? '',
        exchange_rate: settlementRateDefault(currency, documentRate),
        entry_date: todayIso(),
    };

    const handleSubmit = async (values: TreasuryInputValues) => {
        const body: Record<string, string | number> = {};

        if (accountField) {
            body[accountField] = Number(values[accountField]);
        }
        if (kind === 'return_excess') {
            body.amount = values.amount;
        }
        if (needsRate) {
            body.exchange_rate = values.exchange_rate;
            body.entry_date = values.entry_date;
        }

        if (await onSubmit(body)) {
            onSuccess();
        }
    };

    return (
        <TreasuryActionFormDialog<TreasuryInputValues>
            title={title}
            submitLabel={submitLabel}
            schema={SCHEMAS[kind]}
            defaults={defaults}
            isLoading={isProcessing}
            onSubmit={(values) => void handleSubmit(values)}
            onCancel={onClose}
        >
            {accountField && (
                <AsyncSelectField<AccountOption>
                    name={accountField}
                    label={t(
                        kind === 'pay'
                            ? 'form_fields.treasury_actions.bank_account'
                            : 'form_fields.treasury_actions.payment_account',
                    )}
                    url="/api/accounts?is_active=1&postable=1"
                    placeholder={t(
                        'form_fields.treasury_actions.account_placeholder',
                    )}
                    labelFn={(item) =>
                        `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                    }
                />
            )}
            {kind === 'return_excess' && (
                <InputField
                    name="amount"
                    label={t('form_fields.treasury_actions.return_amount')}
                    inputMode="decimal"
                />
            )}
            {needsRate && (
                <>
                    <DatePickerField
                        name="entry_date"
                        label={t('form_fields.treasury_actions.entry_date')}
                    />
                    <InputField
                        name="exchange_rate"
                        label={t(
                            'form_fields.treasury_actions.settlement_rate',
                        )}
                        inputMode="decimal"
                    />
                    <p className="text-xs text-muted-foreground">
                        {t('form_fields.treasury_actions.rate_hint')}
                    </p>
                    <FormFxPreview
                        currency={currency}
                        dateName="entry_date"
                        rateName="exchange_rate"
                        amountName={
                            kind === 'return_excess' ? 'amount' : undefined
                        }
                        amount={kind === 'pay' ? remaining : undefined}
                    />
                </>
            )}
        </TreasuryActionFormDialog>
    );
}
