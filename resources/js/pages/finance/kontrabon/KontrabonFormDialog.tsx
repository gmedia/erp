'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    FinanceField,
    FinanceFormDialog,
} from '@/components/finance/FinanceFormDialog';
import {
    useEligibleDocuments,
    type FinanceDirection,
} from '@/components/finance/useEligibleDocuments';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { useState } from 'react';

type NamedOption = {
    id: number;
    name: string;
};

function defaultAgreedDueDate(): string {
    const date = new Date();
    date.setDate(date.getDate() + 30);

    return toDateInputValue(date);
}

export function KontrabonFormDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [direction, setDirection] = useState<FinanceDirection>('receivable');
    const [customerId, setCustomerId] = useState('');
    const [supplierId, setSupplierId] = useState('');
    const [agreedDueDate, setAgreedDueDate] = useState(defaultAgreedDueDate);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [notes, setNotes] = useState('');
    const [error, setError] = useState<string | null>(null);

    const counterpartyId = direction === 'receivable' ? customerId : supplierId;
    const eligible = useEligibleDocuments(direction, counterpartyId);
    const documents = eligible.data ?? [];

    const toggleDocument = (id: number, checked: boolean) => {
        setError(null);
        setSelectedIds((previous) =>
            checked
                ? [...new Set([...previous, id])]
                : previous.filter((value) => value !== id),
        );
    };

    const handleSubmit = () => {
        if (direction === 'receivable' && customerId === '') {
            setError(t('page.kontrabon.form.customer_required'));

            return;
        }

        if (direction === 'payable' && supplierId === '') {
            setError(t('page.kontrabon.form.supplier_required'));

            return;
        }

        if (selectedIds.length === 0) {
            setError(t('page.kontrabon.form.select_document_required'));

            return;
        }

        setError(null);
        onSubmit({
            type: direction,
            ...(direction === 'receivable'
                ? { customer_id: Number(customerId) }
                : { supplier_id: Number(supplierId) }),
            agreed_due_date: agreedDueDate === '' ? null : agreedDueDate,
            notes: notes.trim() === '' ? null : notes,
            items: selectedIds.map((id) =>
                direction === 'receivable'
                    ? { customer_invoice_id: id }
                    : { supplier_bill_id: id },
            ),
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.kontrabon.form.create_title')}
            description={t('page.kontrabon.form.create_description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="lg"
            submitLabel={t('page.kontrabon.form.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.kontrabon.direction')}
                    htmlFor="kontrabon-direction"
                >
                    <Select
                        value={direction}
                        onValueChange={(value) => {
                            setDirection(value as FinanceDirection);
                            setCustomerId('');
                            setSupplierId('');
                            setSelectedIds([]);
                            setError(null);
                        }}
                    >
                        <SelectTrigger id="kontrabon-direction">
                            <SelectValue
                                placeholder={t(
                                    'page.kontrabon.form.direction_placeholder',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="receivable">
                                {t('page.kontrabon.direction.receivable')}
                            </SelectItem>
                            <SelectItem value="payable">
                                {t('page.kontrabon.direction.payable')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={
                        direction === 'receivable'
                            ? t('page.kontrabon.form.customer')
                            : t('page.kontrabon.form.supplier')
                    }
                >
                    <AsyncSelect<NamedOption>
                        key={direction}
                        value={counterpartyId}
                        onValueChange={(value) => {
                            if (direction === 'receivable') {
                                setCustomerId(value);
                            } else {
                                setSupplierId(value);
                            }
                            setSelectedIds([]);
                            setError(null);
                        }}
                        url={
                            direction === 'receivable'
                                ? '/api/customers'
                                : '/api/suppliers'
                        }
                        labelFn={(option) => option.name}
                        placeholder={
                            direction === 'receivable'
                                ? t('page.kontrabon.form.select_customer')
                                : t('page.kontrabon.form.select_supplier')
                        }
                        label={
                            direction === 'receivable'
                                ? t('page.kontrabon.form.customer')
                                : t('page.kontrabon.form.supplier')
                        }
                    />
                </FinanceField>

                <FinanceField
                    label={t('page.kontrabon.form.agreed_due_date')}
                    htmlFor="kontrabon-agreed-due-date"
                >
                    <FilterDatePicker
                        id="kontrabon-agreed-due-date"
                        value={agreedDueDate}
                        onChange={(event) =>
                            setAgreedDueDate(event.target.value)
                        }
                    />
                </FinanceField>
            </div>

            <div className="space-y-2">
                <div className="text-sm font-medium">
                    {t('page.kontrabon.form.eligible_documents')}
                </div>
                {counterpartyId === '' ? (
                    <p className="rounded-xl bg-secondary/40 px-3 py-4 text-sm text-muted-foreground">
                        {t('page.kontrabon.form.eligible_empty')}
                    </p>
                ) : eligible.isLoading ? (
                    <p className="rounded-xl bg-secondary/40 px-3 py-4 text-sm text-muted-foreground">
                        {t('page.kontrabon.form.eligible_loading')}
                    </p>
                ) : documents.length === 0 ? (
                    <p className="rounded-xl bg-secondary/40 px-3 py-4 text-sm text-muted-foreground">
                        {t('page.kontrabon.form.eligible_none')}
                    </p>
                ) : (
                    <div className="max-h-64 space-y-1 overflow-y-auto">
                        {documents.map((document) => (
                            <label
                                key={document.id}
                                className="flex cursor-pointer items-start gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                            >
                                <Checkbox
                                    checked={selectedIds.includes(document.id)}
                                    onCheckedChange={(checked) =>
                                        toggleDocument(
                                            document.id,
                                            checked === true,
                                        )
                                    }
                                    className="mt-0.5"
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate font-medium">
                                        {document.number}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {t('page.kontrabon.form.document_due', {
                                            date: formatDate(
                                                document.due_date,
                                                { fallback: '—' },
                                            ),
                                        })}{' '}
                                        ·{' '}
                                        {t(
                                            'page.kontrabon.form.document_amount',
                                            {
                                                amount: formatCurrency(
                                                    document.amount_due,
                                                ),
                                            },
                                        )}
                                    </span>
                                </span>
                            </label>
                        ))}
                    </div>
                )}
            </div>

            <FinanceField
                label={t('page.kontrabon.form.notes')}
                htmlFor="kontrabon-notes"
            >
                <Textarea
                    id="kontrabon-notes"
                    value={notes}
                    onChange={(event) => setNotes(event.target.value)}
                    placeholder={t('page.kontrabon.form.notes_placeholder')}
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
