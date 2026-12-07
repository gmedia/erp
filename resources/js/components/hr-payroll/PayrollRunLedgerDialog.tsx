'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { TextareaField } from '@/components/common/TextareaField';
import { TreasuryActionFormDialog } from '@/components/treasury/TreasuryActionFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import {
    payrollRunPaySchema,
    payrollRunReverseSchema,
} from '@/utils/hr-payroll-schemas';
import { todayIso } from '@/utils/treasury-helpers';

interface PayrollRunLedgerDialogProps {
    kind: 'pay' | 'reverse';
    title: string;
    description: string;
    submitLabel: string;
    isProcessing: boolean;
    onSubmit: (body: object) => Promise<boolean>;
    onClose: () => void;
}

interface LedgerValues {
    payment_date: string;
    bank_account_id: string;
    reversal_date: string;
    reason: string;
}

type AccountOption = { id: number } & Record<string, string | number>;

/**
 * Dialog masukan aksi GL payroll: Tandai Dibayar (tanggal + akun kas/bank aktif) dan
 * Balik (tanggal + alasan). Dipasang hanya saat aktif sehingga nilai awal selalu segar.
 */
export function PayrollRunLedgerDialog({
    kind,
    title,
    description,
    submitLabel,
    isProcessing,
    onSubmit,
    onClose,
}: Readonly<PayrollRunLedgerDialogProps>) {
    const { t } = useTranslation();
    const prefix = 'form_fields.payroll_runs';

    const defaults: LedgerValues = {
        payment_date: todayIso(),
        bank_account_id: '',
        reversal_date: todayIso(),
        reason: '',
    };

    const handleSubmit = (values: LedgerValues) => {
        const body =
            kind === 'pay'
                ? {
                      payment_date: values.payment_date,
                      bank_account_id: Number(values.bank_account_id),
                  }
                : {
                      reversal_date: values.reversal_date,
                      reason: values.reason.trim(),
                  };

        void onSubmit(body);
    };

    return (
        <TreasuryActionFormDialog<LedgerValues>
            title={title}
            submitLabel={submitLabel}
            schema={
                kind === 'pay' ? payrollRunPaySchema : payrollRunReverseSchema
            }
            defaults={defaults}
            isLoading={isProcessing}
            onSubmit={handleSubmit}
            onCancel={onClose}
        >
            <p className="text-sm text-muted-foreground">{description}</p>
            {kind === 'pay' ? (
                <>
                    <DatePickerField
                        name="payment_date"
                        label={t(`${prefix}.payment_date`)}
                    />
                    <AsyncSelectField<AccountOption>
                        name="bank_account_id"
                        label={t(`${prefix}.bank_account`)}
                        url="/api/accounts?is_active=1&type=asset&is_cash_flow=1&postable=1"
                        placeholder={t(`${prefix}.bank_account_placeholder`)}
                        labelFn={(item) =>
                            `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                        }
                    />
                </>
            ) : (
                <>
                    <DatePickerField
                        name="reversal_date"
                        label={t(`${prefix}.reversal_date`)}
                    />
                    <TextareaField
                        name="reason"
                        label={t(`${prefix}.reason`)}
                    />
                </>
            )}
        </TreasuryActionFormDialog>
    );
}
