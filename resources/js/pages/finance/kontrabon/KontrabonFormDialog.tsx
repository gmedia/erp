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
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { useState } from 'react';

function defaultAgreedDueDate(): string {
    const date = new Date();
    date.setDate(date.getDate() + 30);

    return toDateInputValue(date);
}

export function KontrabonFormDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<FinanceDialogProps>) {
    const { t } = useTranslation();
    const party = useFinanceParty();
    const [agreedDueDate, setAgreedDueDate] = useState(defaultAgreedDueDate);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    const [notes, setNotes] = useState('');
    const [error, setError] = useState<string | null>(null);

    const { direction, counterpartyId } = party;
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
        if (direction === 'receivable' && party.customerId === '') {
            setError(t('page.kontrabon.form.customer_required'));

            return;
        }

        if (direction === 'payable' && party.supplierId === '') {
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
                ? { customer_id: Number(party.customerId) }
                : { supplier_id: Number(party.supplierId) }),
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
                <FinancePartyFields
                    i18nPrefix="page.kontrabon"
                    directionId="kontrabon-direction"
                    party={party}
                    accessibleName
                    onChange={() => {
                        setSelectedIds([]);
                        setError(null);
                    }}
                />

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

            <FinanceEligibleDocuments
                title={t('page.kontrabon.form.eligible_documents')}
                counterpartyId={counterpartyId}
                isLoading={eligible.isLoading}
                documents={documents}
                messages={{
                    empty: t('page.kontrabon.form.eligible_empty'),
                    loading: t('page.kontrabon.form.eligible_loading'),
                    none: t('page.kontrabon.form.eligible_none'),
                }}
                renderDocument={(document) => (
                    <label
                        key={document.id}
                        className="flex cursor-pointer items-start gap-2 rounded-md bg-secondary/40 px-3 py-2 text-sm"
                    >
                        <Checkbox
                            checked={selectedIds.includes(document.id)}
                            onCheckedChange={(checked) =>
                                toggleDocument(document.id, checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate font-medium">
                                {document.number}
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {t('page.kontrabon.form.document_due', {
                                    date: formatDate(document.due_date, {
                                        fallback: '—',
                                    }),
                                })}{' '}
                                ·{' '}
                                {t('page.kontrabon.form.document_amount', {
                                    amount: formatCurrency(document.amount_due),
                                })}
                            </span>
                        </span>
                    </label>
                )}
            />

            <FinanceTextareaField
                label={t('page.kontrabon.form.notes')}
                id="kontrabon-notes"
                value={notes}
                onChange={setNotes}
                placeholder={t('page.kontrabon.form.notes_placeholder')}
            />

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
