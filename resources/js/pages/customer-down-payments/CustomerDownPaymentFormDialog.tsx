'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { useState } from 'react';
import { applyFormApiError } from './customer-down-payments-errors';
import {
    CUSTOMER_DOWN_PAYMENT_PAYMENT_METHODS,
    isForeignCurrency,
    type CustomerDownPayment,
    type CustomerDownPaymentPaymentMethod,
} from './customer-down-payments-helpers';
import { useCurrencyOptions } from './useCurrencyOptions';

type NamedOption = { id: number; name: string };
type BankAccountOption = { id: number; code: string; name: string };
type TaxGroupOption = { id: number; code: string; name: string };

const FORM_FIELDS = [
    'customer_id',
    'branch_id',
    'dp_date',
    'payment_method',
    'bank_account_id',
    'currency',
    'exchange_rate',
    'amount',
    'tax_group_id',
    'reference',
    'notes',
] as const;

const BANK_ACCOUNT_URL = '/api/accounts?is_active=1&has_children=0';
const TAX_GROUP_URL = '/api/tax-groups?owned=1&is_active=1';

interface CustomerDownPaymentFormDialogProps {
    item?: CustomerDownPayment | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<void>;
}

function defaultCurrency(): string {
    return 'IDR';
}

function initialExchangeRate(item?: CustomerDownPayment | null): string {
    if (!item || !isForeignCurrency(item.currency)) {
        return '';
    }

    return item.exchange_rate;
}

export function CustomerDownPaymentFormDialog({
    item,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<CustomerDownPaymentFormDialogProps>) {
    const { t } = useTranslation();
    const editing = item !== null && item !== undefined;
    const [customerId, setCustomerId] = useState(
        item?.customer ? String(item.customer.id) : '',
    );
    const [branchId, setBranchId] = useState(
        item?.branch ? String(item.branch.id) : '',
    );
    const [dpDate, setDpDate] = useState(
        item?.dp_date
            ? toDateInputValue(item.dp_date)
            : toDateInputValue(new Date()),
    );
    const [paymentMethod, setPaymentMethod] =
        useState<CustomerDownPaymentPaymentMethod>(
            item?.payment_method ?? 'bank_transfer',
        );
    const [bankAccountId, setBankAccountId] = useState(
        item?.bank_account ? String(item.bank_account.id) : '',
    );
    const [currency, setCurrency] = useState(
        item?.currency ?? defaultCurrency(),
    );
    const [exchangeRate, setExchangeRate] = useState(initialExchangeRate(item));
    const [amount, setAmount] = useState(item?.amount ?? '');
    const [taxGroupId, setTaxGroupId] = useState(
        item?.tax_group ? String(item.tax_group.id) : '',
    );
    const [reference, setReference] = useState(item?.reference ?? '');
    const [notes, setNotes] = useState(item?.notes ?? '');
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const currencyOptions = useCurrencyOptions(currency);
    const foreign = isForeignCurrency(currency);

    const clearError = (field: string) => {
        setFieldErrors((previous) => {
            if (!(field in previous)) {
                return previous;
            }

            const next = { ...previous };
            delete next[field];

            return next;
        });
    };

    const validate = (): boolean => {
        const errors: Record<string, string> = {};

        if (customerId === '') {
            errors.customer_id = t(
                'page.customer_down_payments.validation.customer_required',
            );
        }

        if (branchId === '') {
            errors.branch_id = t(
                'page.customer_down_payments.validation.branch_required',
            );
        }

        if (dpDate === '') {
            errors.dp_date = t(
                'page.customer_down_payments.validation.date_required',
            );
        }

        if (bankAccountId === '') {
            errors.bank_account_id = t(
                'page.customer_down_payments.validation.bank_account_required',
            );
        }

        if (amount.trim() === '') {
            errors.amount = t(
                'page.customer_down_payments.validation.amount_required',
            );
        }

        setFieldErrors(errors);

        return Object.keys(errors).length === 0;
    };

    const submitPayload = async (payload: Record<string, unknown>) => {
        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            applyFormApiError(
                error,
                t('page.customer_down_payments.toast.save_failed'),
                FORM_FIELDS,
                setFieldErrors,
            );
        }
    };

    const handleSubmit = () => {
        if (!validate()) {
            return;
        }

        const payload: Record<string, unknown> = {
            customer_id: Number(customerId),
            branch_id: Number(branchId),
            dp_date: dpDate,
            payment_method: paymentMethod,
            bank_account_id: Number(bankAccountId),
            currency: currency.trim().toUpperCase(),
            amount: amount.trim(),
            tax_group_id: taxGroupId === '' ? null : Number(taxGroupId),
            reference: reference.trim() === '' ? null : reference.trim(),
            notes: notes.trim() === '' ? null : notes,
        };

        if (foreign && exchangeRate.trim() !== '') {
            payload.exchange_rate = exchangeRate.trim();
        }

        void submitPayload(payload);
    };

    return (
        <FinanceFormDialog
            title={t(
                editing
                    ? 'page.customer_down_payments.form.edit_title'
                    : 'page.customer_down_payments.form.create_title',
            )}
            description={t(
                editing
                    ? 'page.customer_down_payments.form.edit_description'
                    : 'page.customer_down_payments.form.create_description',
            )}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="xl"
            submitLabel={t('page.customer_down_payments.form.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.customer_down_payments.form.customer')}
                    error={fieldErrors.customer_id}
                >
                    <AsyncSelect<NamedOption>
                        value={customerId}
                        onValueChange={(value) => {
                            setCustomerId(value);
                            clearError('customer_id');
                        }}
                        url="/api/customers"
                        labelFn={(option) => option.name}
                        placeholder={t(
                            'page.customer_down_payments.form.customer_placeholder',
                        )}
                        initialLabel={item?.customer?.name ?? undefined}
                        label={t('page.customer_down_payments.form.customer')}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.branch')}
                    error={fieldErrors.branch_id}
                >
                    <AsyncSelect<NamedOption>
                        value={branchId}
                        onValueChange={(value) => {
                            setBranchId(value);
                            clearError('branch_id');
                        }}
                        url="/api/branches"
                        labelFn={(option) => option.name}
                        placeholder={t(
                            'page.customer_down_payments.form.branch_placeholder',
                        )}
                        initialLabel={item?.branch?.name ?? undefined}
                        label={t('page.customer_down_payments.form.branch')}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.dp_date')}
                    htmlFor="cdp-dp-date"
                    error={fieldErrors.dp_date}
                >
                    <FilterDatePicker
                        id="cdp-dp-date"
                        value={dpDate}
                        invalid={Boolean(fieldErrors.dp_date)}
                        onChange={(event) => {
                            setDpDate(event.target.value);
                            clearError('dp_date');
                        }}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.payment_method')}
                    htmlFor="cdp-payment-method"
                    error={fieldErrors.payment_method}
                >
                    <Select
                        value={paymentMethod}
                        onValueChange={(value) => {
                            setPaymentMethod(
                                value as CustomerDownPaymentPaymentMethod,
                            );
                            clearError('payment_method');
                        }}
                    >
                        <SelectTrigger id="cdp-payment-method">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {CUSTOMER_DOWN_PAYMENT_PAYMENT_METHODS.map(
                                (method) => (
                                    <SelectItem key={method} value={method}>
                                        {t(
                                            `page.customer_down_payments.payment_method.${method}`,
                                        )}
                                    </SelectItem>
                                ),
                            )}
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.bank_account')}
                    error={fieldErrors.bank_account_id}
                >
                    <AsyncSelect<BankAccountOption>
                        value={bankAccountId}
                        onValueChange={(value) => {
                            setBankAccountId(value);
                            clearError('bank_account_id');
                        }}
                        url={BANK_ACCOUNT_URL}
                        labelFn={(option) => `${option.code} — ${option.name}`}
                        placeholder={t(
                            'page.customer_down_payments.form.bank_account_placeholder',
                        )}
                        initialLabel={
                            item?.bank_account
                                ? `${item.bank_account.code} — ${item.bank_account.name}`
                                : undefined
                        }
                        label={t(
                            'page.customer_down_payments.form.bank_account',
                        )}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.currency')}
                    htmlFor="cdp-currency"
                    error={fieldErrors.currency}
                >
                    <Select
                        value={currency}
                        onValueChange={(value) => {
                            setCurrency(value);
                            if (value !== currency) {
                                setExchangeRate('');
                            }
                            clearError('currency');
                            clearError('exchange_rate');
                        }}
                    >
                        <SelectTrigger id="cdp-currency">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {currencyOptions.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>

                {foreign ? (
                    <FinanceField
                        label={t(
                            'page.customer_down_payments.form.exchange_rate',
                        )}
                        htmlFor="cdp-exchange-rate"
                        hint={t(
                            'page.customer_down_payments.form.exchange_rate_hint',
                        )}
                        error={fieldErrors.exchange_rate}
                    >
                        <Input
                            id="cdp-exchange-rate"
                            inputMode="decimal"
                            value={exchangeRate}
                            aria-invalid={
                                fieldErrors.exchange_rate ? true : undefined
                            }
                            onChange={(event) => {
                                setExchangeRate(event.target.value);
                                clearError('exchange_rate');
                            }}
                            placeholder={t(
                                'page.customer_down_payments.form.exchange_rate_placeholder',
                            )}
                        />
                    </FinanceField>
                ) : null}

                <FinanceField
                    label={t('page.customer_down_payments.form.amount')}
                    htmlFor="cdp-amount"
                    hint={t(
                        'page.customer_down_payments.form.amount_before_vat_hint',
                    )}
                    error={fieldErrors.amount}
                >
                    <Input
                        id="cdp-amount"
                        inputMode="decimal"
                        value={amount}
                        aria-invalid={fieldErrors.amount ? true : undefined}
                        onChange={(event) => {
                            setAmount(event.target.value);
                            clearError('amount');
                        }}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.tax_group')}
                    hint={t('page.customer_down_payments.form.tax_group_hint')}
                    error={fieldErrors.tax_group_id}
                >
                    <AsyncSelect<TaxGroupOption>
                        value={taxGroupId}
                        onValueChange={(value) => {
                            setTaxGroupId(value);
                            clearError('tax_group_id');
                        }}
                        url={TAX_GROUP_URL}
                        labelFn={(option) => `${option.code} — ${option.name}`}
                        leadingOption={{
                            value: '',
                            label: t(
                                'page.customer_down_payments.form.no_tax_group',
                            ),
                        }}
                        placeholder={t(
                            'page.customer_down_payments.form.tax_group_placeholder',
                        )}
                        initialLabel={
                            item?.tax_group
                                ? `${item.tax_group.code} — ${item.tax_group.name}`
                                : undefined
                        }
                        label={t('page.customer_down_payments.form.tax_group')}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.customer_down_payments.form.reference')}
                    htmlFor="cdp-reference"
                    error={fieldErrors.reference}
                >
                    <Input
                        id="cdp-reference"
                        value={reference}
                        aria-invalid={fieldErrors.reference ? true : undefined}
                        onChange={(event) => {
                            setReference(event.target.value);
                            clearError('reference');
                        }}
                        placeholder={t(
                            'page.customer_down_payments.form.reference_placeholder',
                        )}
                    />
                </FinanceField>
            </div>

            <FinanceTextareaField
                label={t('page.customer_down_payments.form.notes')}
                id="cdp-notes"
                value={notes}
                onChange={(value) => {
                    setNotes(value);
                    clearError('notes');
                }}
                placeholder={t(
                    'page.customer_down_payments.form.notes_placeholder',
                )}
                error={fieldErrors.notes}
            />
        </FinanceFormDialog>
    );
}
