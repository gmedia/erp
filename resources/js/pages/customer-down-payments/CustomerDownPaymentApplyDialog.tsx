'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { FinanceEligibleDocuments } from '@/components/finance/FinanceEligibleDocuments';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import type { EligibleDocument } from '@/components/finance/useEligibleDocuments';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import { toDateInputValue } from '@/utils/date-format';
import { formatDate } from '@/utils/formatters';
import { useEffect, useMemo, useState } from 'react';
import { applyFormApiError } from './customer-down-payments-errors';
import { formatDownPaymentMoney } from './customer-down-payments-format';
import {
    proposedApplyAmount,
    type CustomerDownPayment,
    type EligibleDownPaymentInvoice,
} from './customer-down-payments-helpers';
import { useEligibleInvoices } from './useEligibleInvoices';

const APPLY_FIELDS = [
    'customer_invoice_id',
    'amount',
    'application_date',
    'notes',
] as const;

interface CustomerDownPaymentApplyDialogProps {
    item: CustomerDownPayment;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<void>;
}

function toEligibleDocument(
    invoice: EligibleDownPaymentInvoice,
): EligibleDocument {
    return {
        id: invoice.id,
        number: invoice.invoice_number ?? `#${invoice.id}`,
        date: invoice.invoice_date,
        due_date: invoice.due_date,
        amount_due: invoice.amount_due,
        currency: invoice.currency,
        exchange_rate: '1',
        status: invoice.status,
    };
}

export function CustomerDownPaymentApplyDialog({
    item,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<CustomerDownPaymentApplyDialogProps>) {
    const { t } = useTranslation();
    const eligible = useEligibleInvoices(item.ulid);
    const invoices = useMemo(() => eligible.data ?? [], [eligible.data]);
    const documents = useMemo(
        () => invoices.map(toEligibleDocument),
        [invoices],
    );
    const [selectedInvoiceId, setSelectedInvoiceId] = useState('');
    const [amount, setAmount] = useState('');
    const [applicationDate, setApplicationDate] = useState(
        toDateInputValue(new Date()),
    );
    const [notes, setNotes] = useState('');
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [error, setError] = useState<string | null>(null);

    const selectedInvoice =
        invoices.find((invoice) => String(invoice.id) === selectedInvoiceId) ??
        null;

    const selectInvoice = (invoice: EligibleDownPaymentInvoice) => {
        setSelectedInvoiceId(String(invoice.id));
        setAmount(
            proposedApplyAmount(item.remaining_amount, invoice.amount_due),
        );
        setError(null);
        setFieldErrors((previous) => {
            const next = { ...previous };
            delete next.customer_invoice_id;
            delete next.amount;

            return next;
        });
    };

    useEffect(() => {
        if (selectedInvoiceId !== '' || invoices.length === 0) {
            return;
        }

        const first = invoices[0];

        if (!first) {
            return;
        }

        setSelectedInvoiceId(String(first.id));
        setAmount(proposedApplyAmount(item.remaining_amount, first.amount_due));
    }, [invoices, item.remaining_amount, selectedInvoiceId]);

    const submitPayload = async (payload: Record<string, unknown>) => {
        try {
            await onSubmit(payload);
            onClose();
        } catch (submitError) {
            applyFormApiError(
                submitError,
                t('page.customer_down_payments.toast.apply_failed'),
                APPLY_FIELDS,
                setFieldErrors,
            );
        }
    };

    const handleSubmit = () => {
        const errors: Record<string, string> = {};

        if (selectedInvoiceId === '') {
            setError(
                t('page.customer_down_payments.apply.select_invoice_required'),
            );

            return;
        }

        if (amount.trim() === '') {
            errors.amount = t(
                'page.customer_down_payments.apply.amount_required',
            );
        }

        setFieldErrors(errors);

        if (Object.keys(errors).length > 0) {
            return;
        }

        setError(null);
        void submitPayload({
            customer_invoice_id: Number(selectedInvoiceId),
            amount: amount.trim(),
            application_date: applicationDate === '' ? null : applicationDate,
            notes: notes.trim() === '' ? null : notes,
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.customer_down_payments.apply.title')}
            description={t('page.customer_down_payments.apply.description', {
                number: item.dp_number ?? '',
            })}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="xl"
            submitLabel={t('page.customer_down_payments.apply.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t(
                        'page.customer_down_payments.apply.remaining_down_payment',
                    )}
                >
                    <div className="flex h-8 items-center rounded-[6px] bg-secondary px-2.5 text-sm font-medium tabular-nums">
                        {formatDownPaymentMoney(
                            item.remaining_amount,
                            item.currency,
                        )}
                    </div>
                </FinanceField>
                <FinanceField
                    label={t(
                        'page.customer_down_payments.apply.invoice_balance',
                    )}
                >
                    <div className="flex h-8 items-center rounded-[6px] bg-secondary px-2.5 text-sm font-medium tabular-nums">
                        {selectedInvoice
                            ? formatDownPaymentMoney(
                                  selectedInvoice.amount_due,
                                  selectedInvoice.currency,
                              )
                            : '—'}
                    </div>
                </FinanceField>
            </div>

            <RadioGroup
                value={selectedInvoiceId}
                onValueChange={(value) => {
                    const invoice = invoices.find(
                        (row) => String(row.id) === value,
                    );

                    if (invoice) {
                        selectInvoice(invoice);
                    }
                }}
                className="gap-0"
            >
                <FinanceEligibleDocuments
                    title={t(
                        'page.customer_down_payments.apply.eligible_invoices',
                    )}
                    counterpartyId={String(item.customer?.id ?? '')}
                    isLoading={eligible.isLoading}
                    documents={documents}
                    messages={{
                        empty: t(
                            'page.customer_down_payments.apply.eligible_empty',
                        ),
                        loading: t(
                            'page.customer_down_payments.apply.eligible_loading',
                        ),
                        none: t(
                            'page.customer_down_payments.apply.eligible_none',
                        ),
                    }}
                    renderDocument={(document) => {
                        const invoice = invoices.find(
                            (row) => row.id === document.id,
                        );
                        const selected =
                            selectedInvoiceId === String(document.id);
                        const radioId = `cdp-invoice-radio-${document.id}`;
                        const labelId = `${radioId}-label`;

                        return (
                            <div
                                key={document.id}
                                className={cn(
                                    'flex items-start gap-2 rounded-md px-3 py-2 text-sm',
                                    selected
                                        ? 'bg-secondary'
                                        : 'bg-secondary/40',
                                )}
                            >
                                <RadioGroupItem
                                    id={radioId}
                                    value={String(document.id)}
                                    aria-labelledby={labelId}
                                    className="mt-0.5"
                                />
                                <label
                                    htmlFor={radioId}
                                    id={labelId}
                                    className="min-w-0 flex-1 cursor-pointer"
                                >
                                    <span className="block truncate font-medium">
                                        {document.number}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {t(
                                            'page.customer_down_payments.apply.invoice_due',
                                            {
                                                date: formatDate(
                                                    document.due_date,
                                                    { fallback: '—' },
                                                ),
                                            },
                                        )}{' '}
                                        ·{' '}
                                        {t(
                                            'page.customer_down_payments.apply.invoice_balance_value',
                                            {
                                                amount: formatDownPaymentMoney(
                                                    document.amount_due,
                                                    document.currency,
                                                ),
                                            },
                                        )}
                                    </span>
                                    {invoice?.branch?.name ? (
                                        <span className="block text-xs text-muted-foreground">
                                            {invoice.branch.name}
                                        </span>
                                    ) : null}
                                </label>
                            </div>
                        );
                    }}
                />
            </RadioGroup>

            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.customer_down_payments.apply.amount')}
                    htmlFor="cdp-apply-amount"
                    error={fieldErrors.amount}
                >
                    <Input
                        id="cdp-apply-amount"
                        inputMode="decimal"
                        value={amount}
                        aria-invalid={fieldErrors.amount ? true : undefined}
                        onChange={(event) => {
                            setAmount(event.target.value);
                            setFieldErrors((previous) => {
                                if (!('amount' in previous)) {
                                    return previous;
                                }

                                const next = { ...previous };
                                delete next.amount;

                                return next;
                            });
                        }}
                    />
                </FinanceField>

                <FinanceField
                    label={t(
                        'page.customer_down_payments.apply.application_date',
                    )}
                    htmlFor="cdp-apply-date"
                    hint={t(
                        'page.customer_down_payments.apply.application_date_hint',
                    )}
                    error={fieldErrors.application_date}
                >
                    <FilterDatePicker
                        id="cdp-apply-date"
                        value={applicationDate}
                        invalid={Boolean(fieldErrors.application_date)}
                        onChange={(event) => {
                            setApplicationDate(event.target.value);
                            setFieldErrors((previous) => {
                                if (!('application_date' in previous)) {
                                    return previous;
                                }

                                const next = { ...previous };
                                delete next.application_date;

                                return next;
                            });
                        }}
                    />
                </FinanceField>
            </div>

            <FinanceTextareaField
                label={t('page.customer_down_payments.apply.notes')}
                id="cdp-apply-notes"
                value={notes}
                onChange={setNotes}
                placeholder={t(
                    'page.customer_down_payments.apply.notes_placeholder',
                )}
                error={fieldErrors.notes}
            />

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
