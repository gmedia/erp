'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
    type FinanceDialogProps,
} from '@/components/finance/FinanceFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { useState } from 'react';
import type { PostDatedCheck } from './post-dated-checks-helpers';

type BankAccountOption = {
    id: number;
    code: string;
    name: string;
};

type BankDateAction = 'deposit' | 'clear';

type BankDateDialogProps = Readonly<
    FinanceDialogProps & { check: PostDatedCheck }
>;

const BANK_ACCOUNT_URL = '/api/accounts?is_active=1&has_children=0';

// Setor dan cairkan sama-sama meminta tanggal + akun bank; hanya nama kolom
// payload dan id input tanggal yang berbeda.
const BANK_DATE_ACTIONS = {
    deposit: { dateField: 'deposited_at', dateInputId: 'pdc-deposited-at' },
    clear: { dateField: 'cleared_date', dateInputId: 'pdc-cleared-date' },
} as const;

function bankAccountLabel(account: BankAccountOption): string {
    return `${account.code} — ${account.name}`;
}

function defaultBankAccountId(check: PostDatedCheck): string {
    return check.bank_account ? String(check.bank_account.id) : '';
}

function PostDatedCheckBankDateDialog({
    action,
    check,
    isSaving,
    onClose,
    onSubmit,
}: BankDateDialogProps & Readonly<{ action: BankDateAction }>) {
    const { t } = useTranslation();
    const { dateField, dateInputId } = BANK_DATE_ACTIONS[action];
    const prefix = `page.post_dated_checks.${action}`;
    const [date, setDate] = useState(toDateInputValue(new Date()));
    const [bankAccountId, setBankAccountId] = useState(
        defaultBankAccountId(check),
    );
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = () => {
        if (date === '' || bankAccountId === '') {
            setError(t(`${prefix}.required`));

            return;
        }

        setError(null);
        onSubmit({
            [dateField]: date,
            bank_account_id: Number(bankAccountId),
        });
    };

    return (
        <FinanceFormDialog
            title={t(`${prefix}.title`)}
            description={t(`${prefix}.description`)}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t(`${prefix}.submit`)}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t(`${prefix}.${dateField}`)}
                    htmlFor={dateInputId}
                >
                    <FilterDatePicker
                        id={dateInputId}
                        value={date}
                        onChange={(event) => setDate(event.target.value)}
                    />
                </FinanceField>
                <FinanceField label={t(`${prefix}.bank_account`)}>
                    <AsyncSelect<BankAccountOption>
                        value={bankAccountId}
                        onValueChange={(value) => {
                            setBankAccountId(value);
                            setError(null);
                        }}
                        url={BANK_ACCOUNT_URL}
                        label={t(`${prefix}.bank_account`)}
                        labelFn={bankAccountLabel}
                        placeholder={t(`${prefix}.select_bank_account`)}
                        initialLabel={
                            check.bank_account
                                ? bankAccountLabel(check.bank_account)
                                : undefined
                        }
                    />
                </FinanceField>
            </div>

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}

export function PostDatedCheckDepositDialog(props: BankDateDialogProps) {
    return <PostDatedCheckBankDateDialog action="deposit" {...props} />;
}

export function PostDatedCheckClearDialog(props: BankDateDialogProps) {
    return <PostDatedCheckBankDateDialog action="clear" {...props} />;
}

export function PostDatedCheckBounceDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<FinanceDialogProps>) {
    const { t } = useTranslation();
    const [bouncedDate, setBouncedDate] = useState(
        toDateInputValue(new Date()),
    );
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = () => {
        if (bouncedDate === '' || reason.trim() === '') {
            setError(t('page.post_dated_checks.bounce.required'));

            return;
        }

        setError(null);
        onSubmit({
            bounced_date: bouncedDate,
            bounce_reason: reason.trim(),
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.post_dated_checks.bounce.title')}
            description={t('page.post_dated_checks.bounce.description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t('page.post_dated_checks.bounce.submit')}
        >
            <FinanceField
                label={t('page.post_dated_checks.bounce.bounced_date')}
                htmlFor="pdc-bounced-date"
            >
                <FilterDatePicker
                    id="pdc-bounced-date"
                    value={bouncedDate}
                    onChange={(event) => setBouncedDate(event.target.value)}
                />
            </FinanceField>
            <FinanceTextareaField
                label={t('page.post_dated_checks.bounce.bounce_reason')}
                id="pdc-bounce-reason"
                value={reason}
                onChange={setReason}
                placeholder={t(
                    'page.post_dated_checks.bounce.bounce_reason_placeholder',
                )}
            />

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
