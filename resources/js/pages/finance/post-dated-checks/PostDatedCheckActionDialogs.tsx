'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    FinanceField,
    FinanceFormDialog,
} from '@/components/finance/FinanceFormDialog';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { useState } from 'react';
import type { PostDatedCheck } from './post-dated-checks-helpers';

type BankAccountOption = {
    id: number;
    code: string;
    name: string;
};

const BANK_ACCOUNT_URL = '/api/accounts?is_active=1&has_children=0';

function bankAccountLabel(account: BankAccountOption): string {
    return `${account.code} — ${account.name}`;
}

function defaultBankAccountId(check: PostDatedCheck): string {
    return check.bank_account ? String(check.bank_account.id) : '';
}

export function PostDatedCheckDepositDialog({
    check,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    check: PostDatedCheck;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [depositedAt, setDepositedAt] = useState(
        toDateInputValue(new Date()),
    );
    const [bankAccountId, setBankAccountId] = useState(
        defaultBankAccountId(check),
    );
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = () => {
        if (depositedAt === '' || bankAccountId === '') {
            setError(t('page.post_dated_checks.deposit.required'));

            return;
        }

        setError(null);
        onSubmit({
            deposited_at: depositedAt,
            bank_account_id: Number(bankAccountId),
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.post_dated_checks.deposit.title')}
            description={t('page.post_dated_checks.deposit.description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t('page.post_dated_checks.deposit.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.post_dated_checks.deposit.deposited_at')}
                    htmlFor="pdc-deposited-at"
                >
                    <FilterDatePicker
                        id="pdc-deposited-at"
                        value={depositedAt}
                        onChange={(event) => setDepositedAt(event.target.value)}
                    />
                </FinanceField>
                <FinanceField
                    label={t('page.post_dated_checks.deposit.bank_account')}
                >
                    <AsyncSelect<BankAccountOption>
                        value={bankAccountId}
                        onValueChange={(value) => {
                            setBankAccountId(value);
                            setError(null);
                        }}
                        url={BANK_ACCOUNT_URL}
                        labelFn={bankAccountLabel}
                        placeholder={t(
                            'page.post_dated_checks.deposit.select_bank_account',
                        )}
                        initialLabel={
                            check.bank_account
                                ? bankAccountLabel({
                                      id: check.bank_account.id,
                                      code: check.bank_account.code,
                                      name: check.bank_account.name,
                                  })
                                : undefined
                        }
                    />
                </FinanceField>
            </div>

            {error ? (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            ) : null}
        </FinanceFormDialog>
    );
}

export function PostDatedCheckClearDialog({
    check,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    check: PostDatedCheck;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [clearedDate, setClearedDate] = useState(
        toDateInputValue(new Date()),
    );
    const [bankAccountId, setBankAccountId] = useState(
        defaultBankAccountId(check),
    );
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = () => {
        if (clearedDate === '' || bankAccountId === '') {
            setError(t('page.post_dated_checks.clear.required'));

            return;
        }

        setError(null);
        onSubmit({
            cleared_date: clearedDate,
            bank_account_id: Number(bankAccountId),
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.post_dated_checks.clear.title')}
            description={t('page.post_dated_checks.clear.description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t('page.post_dated_checks.clear.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.post_dated_checks.clear.cleared_date')}
                    htmlFor="pdc-cleared-date"
                >
                    <FilterDatePicker
                        id="pdc-cleared-date"
                        value={clearedDate}
                        onChange={(event) => setClearedDate(event.target.value)}
                    />
                </FinanceField>
                <FinanceField
                    label={t('page.post_dated_checks.clear.bank_account')}
                >
                    <AsyncSelect<BankAccountOption>
                        value={bankAccountId}
                        onValueChange={(value) => {
                            setBankAccountId(value);
                            setError(null);
                        }}
                        url={BANK_ACCOUNT_URL}
                        labelFn={bankAccountLabel}
                        placeholder={t(
                            'page.post_dated_checks.clear.select_bank_account',
                        )}
                        initialLabel={
                            check.bank_account
                                ? bankAccountLabel({
                                      id: check.bank_account.id,
                                      code: check.bank_account.code,
                                      name: check.bank_account.name,
                                  })
                                : undefined
                        }
                    />
                </FinanceField>
            </div>

            {error ? (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            ) : null}
        </FinanceFormDialog>
    );
}

export function PostDatedCheckBounceDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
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
            <FinanceField
                label={t('page.post_dated_checks.bounce.bounce_reason')}
                htmlFor="pdc-bounce-reason"
            >
                <Textarea
                    id="pdc-bounce-reason"
                    value={reason}
                    onChange={(event) => setReason(event.target.value)}
                    placeholder={t(
                        'page.post_dated_checks.bounce.bounce_reason_placeholder',
                    )}
                />
            </FinanceField>

            {error ? (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            ) : null}
        </FinanceFormDialog>
    );
}
