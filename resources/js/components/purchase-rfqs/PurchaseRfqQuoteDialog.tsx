'use client';

import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumber } from '@/utils/formatters';
import { useState } from 'react';
import { toast } from 'sonner';
import type {
    PurchaseRfq,
    PurchaseRfqItem,
    PurchaseRfqQuotePayload,
    PurchaseRfqSupplier,
} from './types';

interface QuoteRow {
    item: PurchaseRfqItem;
    unit_price: string;
    lead_time_days: string;
    validity_date: string;
    notes: string;
}

export function PurchaseRfqQuoteDialog({
    rfq,
    supplier,
    onClose,
    onSubmit,
}: Readonly<{
    rfq: PurchaseRfq;
    supplier: PurchaseRfqSupplier;
    onClose: () => void;
    onSubmit: (payload: PurchaseRfqQuotePayload) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [rows, setRows] = useState<QuoteRow[]>(() =>
        (rfq.items ?? []).map((item) => {
            const existing = (supplier.quotes ?? []).find(
                (quote) => quote.purchase_rfq_item_id === item.id,
            );

            return {
                item,
                unit_price: existing?.unit_price ?? '',
                lead_time_days:
                    existing?.lead_time_days !== null &&
                    existing?.lead_time_days !== undefined
                        ? String(existing.lead_time_days)
                        : '',
                validity_date: existing?.validity_date ?? '',
                notes: existing?.notes ?? '',
            };
        }),
    );
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const updateRow = (index: number, changes: Partial<QuoteRow>) => {
        setRows((previous) =>
            previous.map((row, rowIndex) =>
                rowIndex === index ? { ...row, ...changes } : row,
            ),
        );
        setFormError(null);
    };

    const submit = async () => {
        const payloads: PurchaseRfqQuotePayload[] = [];

        for (const row of rows) {
            if (row.unit_price.trim() === '') {
                continue;
            }

            const unitPrice = Number(row.unit_price);

            if (!Number.isFinite(unitPrice) || unitPrice < 0) {
                setFormError(t('purchase_rfq.invalid_unit_price'));

                return;
            }

            payloads.push({
                supplier_id: supplier.supplier_id,
                purchase_rfq_item_id: row.item.id,
                unit_price: unitPrice,
                lead_time_days:
                    row.lead_time_days.trim() === ''
                        ? null
                        : Number(row.lead_time_days),
                validity_date: row.validity_date.trim() || null,
                notes: row.notes.trim() || null,
            });
        }

        if (payloads.length === 0) {
            setFormError(t('purchase_rfq.ui.quote.required_price'));

            return;
        }

        setSaving(true);
        setFormError(null);

        try {
            for (const payload of payloads) {
                await onSubmit(payload);
            }
            toast.success(t('purchase_rfq.ui.toast.quote_saved'));
            onClose();
        } catch (error) {
            setFormError(parseApiError(error).message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <FinanceFormDialog
            title={`${t('purchase_rfq.ui.quote.title')} — ${supplier.supplier?.name ?? ''}`}
            description={t('purchase_rfq.ui.quote.description')}
            isSaving={saving}
            submitLabel={
                saving
                    ? t('purchase_rfq.ui.quote.saving')
                    : t('purchase_rfq.ui.quote.save')
            }
            onClose={onClose}
            onSubmit={() => void submit()}
            size="xl"
        >
            <FinanceFormError message={formError} />
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('purchase_rfq.ui.quote.no_items')}
                </p>
            ) : null}
            {rows.map((row, index) => (
                <div
                    key={row.item.id}
                    className="space-y-3 rounded-xl bg-secondary/50 p-3"
                >
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <div className="text-sm font-medium">
                            {row.item.description}
                        </div>
                        <div className="text-xs text-muted-foreground">
                            {t('purchase_rfq.ui.comparison.qty')}:{' '}
                            {formatNumber(row.item.quantity, {
                                maximumFractionDigits: 4,
                            })}
                        </div>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <FinanceField
                            label={t('purchase_rfq.ui.quote.unit_price')}
                        >
                            <Input
                                type="number"
                                min="0"
                                step="0.0001"
                                value={row.unit_price}
                                onChange={(event) =>
                                    updateRow(index, {
                                        unit_price: event.target.value,
                                    })
                                }
                            />
                        </FinanceField>
                        <FinanceField
                            label={t('purchase_rfq.ui.quote.lead_time_days')}
                        >
                            <Input
                                type="number"
                                min="0"
                                step="1"
                                value={row.lead_time_days}
                                onChange={(event) =>
                                    updateRow(index, {
                                        lead_time_days: event.target.value,
                                    })
                                }
                            />
                        </FinanceField>
                        <FinanceField
                            label={t('purchase_rfq.ui.quote.validity_date')}
                        >
                            <Input
                                type="date"
                                value={row.validity_date}
                                onChange={(event) =>
                                    updateRow(index, {
                                        validity_date: event.target.value,
                                    })
                                }
                            />
                        </FinanceField>
                        <FinanceField label={t('purchase_rfq.ui.quote.notes')}>
                            <Input
                                value={row.notes}
                                onChange={(event) =>
                                    updateRow(index, {
                                        notes: event.target.value,
                                    })
                                }
                            />
                        </FinanceField>
                    </div>
                </div>
            ))}
        </FinanceFormDialog>
    );
}
