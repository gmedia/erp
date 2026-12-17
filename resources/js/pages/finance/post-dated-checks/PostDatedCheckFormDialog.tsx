'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { FinanceEligibleDocuments } from '@/components/finance/FinanceEligibleDocuments';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
    type FinanceDialogProps,
} from '@/components/finance/FinanceFormDialog';
import { FinancePartyFields } from '@/components/finance/FinancePartyFields';
import { useEligibleDocuments } from '@/components/finance/useEligibleDocuments';
import { useFinanceParty } from '@/components/finance/useFinanceParty';
import { Checkbox } from '@/components/ui/checkbox';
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
import { FORMAT_LOCALE, formatDate } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    getRegionalNumberFormatSettings,
} from '@/utils/number-format';
import { useState } from 'react';

function defaultMaturityDate(): string {
    const date = new Date();
    date.setDate(date.getDate() + 30);

    return toDateInputValue(date);
}

export function PostDatedCheckFormDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<FinanceDialogProps>) {
    const { t } = useTranslation();
    const party = useFinanceParty();
    const [checkNumber, setCheckNumber] = useState('');
    const [issuerBank, setIssuerBank] = useState('');
    const [issueDate, setIssueDate] = useState(toDateInputValue(new Date()));
    const [maturityDate, setMaturityDate] = useState(defaultMaturityDate);
    const [currencyCode, setCurrencyCode] = useState(
        getRegionalNumberFormatSettings().currency || 'IDR',
    );
    const [exchangeRate, setExchangeRate] = useState('1');
    const [amount, setAmount] = useState('');
    const [notes, setNotes] = useState('');
    const [allocations, setAllocations] = useState<Record<number, string>>({});
    const [error, setError] = useState<string | null>(null);

    const { direction, counterpartyId } = party;
    const eligible = useEligibleDocuments(
        direction,
        counterpartyId,
        currencyCode,
    );
    const documents = eligible.data ?? [];
    const totalAllocated = Object.values(allocations).reduce(
        (total, value) => total + Number(value || 0),
        0,
    );
    const amountValue = Number(amount || 0);
    const remaining = amountValue - totalAllocated;

    const formatMoney = (value: string | number) =>
        formatCurrencyByRegionalSettings(value, {
            locale: FORMAT_LOCALE,
            currency: currencyCode,
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });

    const resetAllocations = () => {
        setAllocations({});
        setError(null);
    };

    const toggleDocument = (documentId: number, checked: boolean) => {
        setError(null);
        setAllocations((previous) => {
            const next = { ...previous };

            if (checked) {
                const document = documents.find((row) => row.id === documentId);
                next[documentId] = document?.amount_due ?? '';
            } else {
                delete next[documentId];
            }

            return next;
        });
    };

    const setAllocatedAmount = (documentId: number, value: string) => {
        setError(null);
        setAllocations((previous) => ({
            ...previous,
            [documentId]: value,
        }));
    };

    const handleSubmit = () => {
        if (direction === 'receivable' && party.customerId === '') {
            setError(t('page.post_dated_checks.form.customer_required'));

            return;
        }

        if (direction === 'payable' && party.supplierId === '') {
            setError(t('page.post_dated_checks.form.supplier_required'));

            return;
        }

        if (checkNumber.trim() === '') {
            setError(t('page.post_dated_checks.form.check_number_required'));

            return;
        }

        if (issuerBank.trim() === '') {
            setError(t('page.post_dated_checks.form.issuer_bank_required'));

            return;
        }

        if (amountValue <= 0) {
            setError(t('page.post_dated_checks.form.amount_required'));

            return;
        }

        if (issueDate === '' || maturityDate === '') {
            setError(t('page.post_dated_checks.form.maturity_after_issue'));

            return;
        }

        if (maturityDate < issueDate) {
            setError(t('page.post_dated_checks.form.maturity_after_issue'));

            return;
        }

        const allocationRows = Object.entries(allocations).filter(
            ([, value]) => Number(value || 0) > 0,
        );

        if (allocationRows.length === 0) {
            setError(t('page.post_dated_checks.form.no_allocations_error'));

            return;
        }

        if (Math.abs(totalAllocated - amountValue) > 0.005) {
            setError(t('page.post_dated_checks.form.mismatch_error'));

            return;
        }

        setError(null);
        onSubmit({
            direction,
            ...(direction === 'receivable'
                ? { customer_id: Number(party.customerId) }
                : { supplier_id: Number(party.supplierId) }),
            check_number: checkNumber.trim(),
            issuer_bank_name: issuerBank.trim(),
            issue_date: issueDate,
            maturity_date: maturityDate,
            currency_code: currencyCode.toUpperCase(),
            exchange_rate:
                currencyCode.toUpperCase() === 'IDR'
                    ? '1'
                    : exchangeRate.trim() || '1',
            amount: amount.trim(),
            notes: notes.trim() === '' ? null : notes,
            allocations: allocationRows.map(([id, value]) =>
                direction === 'receivable'
                    ? {
                          customer_invoice_id: Number(id),
                          allocated_amount: value,
                      }
                    : {
                          supplier_bill_id: Number(id),
                          allocated_amount: value,
                      },
            ),
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.post_dated_checks.form.create_title')}
            description={t('page.post_dated_checks.form.create_description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="xl"
            submitLabel={t('page.post_dated_checks.form.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinancePartyFields
                    i18nPrefix="page.post_dated_checks"
                    directionId="pdc-direction"
                    party={party}
                    onChange={resetAllocations}
                />

                <FinanceField
                    label={t('page.post_dated_checks.form.check_number')}
                    htmlFor="pdc-check-number"
                >
                    <Input
                        id="pdc-check-number"
                        value={checkNumber}
                        onChange={(event) => setCheckNumber(event.target.value)}
                        placeholder={t(
                            'page.post_dated_checks.form.check_number_placeholder',
                        )}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.issuer_bank')}
                    htmlFor="pdc-issuer-bank"
                >
                    <Input
                        id="pdc-issuer-bank"
                        value={issuerBank}
                        onChange={(event) => setIssuerBank(event.target.value)}
                        placeholder={t(
                            'page.post_dated_checks.form.issuer_bank_placeholder',
                        )}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.issue_date')}
                    htmlFor="pdc-issue-date"
                >
                    <FilterDatePicker
                        id="pdc-issue-date"
                        value={issueDate}
                        onChange={(event) => setIssueDate(event.target.value)}
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.maturity_date')}
                    htmlFor="pdc-maturity-date"
                >
                    <FilterDatePicker
                        id="pdc-maturity-date"
                        value={maturityDate}
                        onChange={(event) =>
                            setMaturityDate(event.target.value)
                        }
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.currency')}
                    htmlFor="pdc-currency"
                >
                    <Select
                        value={currencyCode}
                        onValueChange={(value) => {
                            setCurrencyCode(value);
                            if (value === 'IDR') {
                                setExchangeRate('1');
                            }
                            resetAllocations();
                        }}
                    >
                        <SelectTrigger id="pdc-currency">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="IDR">IDR</SelectItem>
                            <SelectItem value="USD">USD</SelectItem>
                            <SelectItem value="EUR">EUR</SelectItem>
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.exchange_rate')}
                    htmlFor="pdc-exchange-rate"
                >
                    <Input
                        id="pdc-exchange-rate"
                        inputMode="decimal"
                        value={exchangeRate}
                        disabled={currencyCode === 'IDR'}
                        onChange={(event) =>
                            setExchangeRate(event.target.value)
                        }
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.post_dated_checks.form.amount')}
                    htmlFor="pdc-amount"
                >
                    <Input
                        id="pdc-amount"
                        inputMode="decimal"
                        value={amount}
                        onChange={(event) => setAmount(event.target.value)}
                    />
                </FinanceField>
            </div>

            <FinanceEligibleDocuments
                title={t('page.post_dated_checks.form.allocations')}
                counterpartyId={counterpartyId}
                isLoading={eligible.isLoading}
                documents={documents}
                messages={{
                    empty: t('page.post_dated_checks.form.allocations_empty'),
                    loading: t(
                        'page.post_dated_checks.form.allocations_loading',
                    ),
                    none: t('page.post_dated_checks.form.allocations_none'),
                }}
                renderDocument={(document) => {
                    const checked = document.id in allocations;

                    return (
                        <div
                            key={document.id}
                            className="flex flex-wrap items-center gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                        >
                            <Checkbox
                                checked={checked}
                                onCheckedChange={(value) =>
                                    toggleDocument(document.id, value === true)
                                }
                            />
                            <div className="min-w-0 flex-1">
                                <div className="truncate font-medium">
                                    {document.number}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {t(
                                        'page.post_dated_checks.form.document_due',
                                        {
                                            date: formatDate(
                                                document.due_date,
                                                {
                                                    fallback: '—',
                                                },
                                            ),
                                        },
                                    )}{' '}
                                    · {formatMoney(document.amount_due)}
                                </div>
                            </div>
                            <Input
                                aria-label={t(
                                    'page.post_dated_checks.form.allocated_amount',
                                )}
                                inputMode="decimal"
                                value={allocations[document.id] ?? ''}
                                disabled={!checked}
                                onChange={(event) =>
                                    setAllocatedAmount(
                                        document.id,
                                        event.target.value,
                                    )
                                }
                                className="w-32 text-right tabular-nums"
                            />
                        </div>
                    );
                }}
                footer={
                    <div className="flex flex-wrap items-center justify-end gap-4 text-xs text-muted-foreground">
                        <span>
                            {t('page.post_dated_checks.form.allocated_total')}:{' '}
                            <span className="font-medium text-foreground tabular-nums">
                                {formatMoney(totalAllocated)}
                            </span>
                        </span>
                        <span>
                            {t('page.post_dated_checks.form.remaining')}:{' '}
                            <span className="font-medium text-foreground tabular-nums">
                                {formatMoney(remaining)}
                            </span>
                        </span>
                    </div>
                }
            />

            <FinanceTextareaField
                label={t('page.post_dated_checks.form.notes')}
                id="pdc-notes"
                value={notes}
                onChange={setNotes}
                placeholder={t('page.post_dated_checks.form.notes_placeholder')}
            />

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
