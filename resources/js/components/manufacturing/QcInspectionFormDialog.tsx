'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    ManufacturingPaginatedResponse,
    QcInspectionPlan,
} from '@/types/manufacturing-advanced';
import { useQuery } from '@tanstack/react-query';
import { useMemo, useState } from 'react';

import {
    ManufacturingField,
    ManufacturingFormDialog,
} from './manufacturing-ui';

type CodedOption = {
    id: number;
    code: string;
    name: string;
};

type SourceOption = {
    id: number;
    gr_number?: string;
    order_number?: string;
};

type LotOption = {
    id: number;
    lot_number: string;
};

type QcInspectionFormState = {
    inspection_number: string;
    qc_inspection_plan_id: string;
    source_type: 'goods_receipt' | 'production_order';
    source_id: string;
    product_id: string;
    product_lot_id: string;
    inspected_qty: string;
    passed_qty: string;
    failed_qty: string;
    notes: string;
};

function emptyState(): QcInspectionFormState {
    return {
        inspection_number: '',
        qc_inspection_plan_id: '',
        source_type: 'goods_receipt',
        source_id: '',
        product_id: '',
        product_lot_id: '',
        inspected_qty: '0',
        passed_qty: '0',
        failed_qty: '0',
        notes: '',
    };
}

export function QcInspectionFormDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<QcInspectionFormState>(emptyState);

    const plansQuery = useQuery({
        queryKey: ['qc-inspection-plan-options'],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<QcInspectionPlan>
            >('/api/qc-inspection-plans', {
                params: { per_page: 100, is_active: 1 },
            });

            return data.data;
        },
    });

    const sourceUrl =
        form.source_type === 'goods_receipt'
            ? '/api/goods-receipts'
            : '/api/production-orders';

    const lotUrl = useMemo(
        () =>
            form.product_id === ''
                ? '/api/product-lots'
                : `/api/product-lots?product_id=${form.product_id}`,
        [form.product_id],
    );

    const set = <K extends keyof QcInspectionFormState>(
        key: K,
        value: QcInspectionFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const canSubmit =
        form.inspection_number.trim() !== '' &&
        form.source_id !== '' &&
        form.product_id !== '';

    const buildPayload = (): Record<string, unknown> => ({
        inspection_number: form.inspection_number.trim(),
        qc_inspection_plan_id:
            form.qc_inspection_plan_id === ''
                ? null
                : Number(form.qc_inspection_plan_id),
        source_type: form.source_type,
        source_id: Number(form.source_id),
        product_id: Number(form.product_id),
        product_lot_id:
            form.product_lot_id === '' ? null : Number(form.product_lot_id),
        inspected_qty: form.inspected_qty.trim() || '0',
        passed_qty: form.passed_qty.trim() || '0',
        failed_qty: form.failed_qty.trim() || '0',
        notes: form.notes.trim() === '' ? null : form.notes,
    });

    return (
        <ManufacturingFormDialog
            title={t('page.qc_inspections.add_inspection')}
            description={t('page.qc_inspections.inspection_form_description')}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="lg"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.qc_inspections.inspection_number')}
                    htmlFor="qc-inspection-number"
                >
                    <Input
                        id="qc-inspection-number"
                        value={form.inspection_number}
                        onChange={(event) =>
                            set('inspection_number', event.target.value)
                        }
                        maxLength={40}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.plan')}
                    htmlFor="qc-inspection-plan"
                >
                    <Select
                        value={form.qc_inspection_plan_id || 'none'}
                        onValueChange={(value) => {
                            const planId = value === 'none' ? '' : value;
                            set('qc_inspection_plan_id', planId);
                            const plan = (plansQuery.data ?? []).find(
                                (item) => String(item.id) === planId,
                            );
                            if (
                                plan?.product_id !== null &&
                                plan?.product_id !== undefined
                            ) {
                                set('product_id', String(plan.product_id));
                            }
                        }}
                    >
                        <SelectTrigger id="qc-inspection-plan">
                            <SelectValue
                                placeholder={t(
                                    'page.qc_inspections.select_plan',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="none">
                                {t('page.qc_inspections.no_plan')}
                            </SelectItem>
                            {(plansQuery.data ?? []).map((plan) => (
                                <SelectItem
                                    key={plan.id}
                                    value={String(plan.id)}
                                >
                                    {plan.code} — {plan.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.source_type')}
                    htmlFor="qc-inspection-source-type"
                >
                    <Select
                        value={form.source_type}
                        onValueChange={(value) => {
                            set(
                                'source_type',
                                value as QcInspectionFormState['source_type'],
                            );
                            set('source_id', '');
                        }}
                    >
                        <SelectTrigger id="qc-inspection-source-type">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="goods_receipt">
                                {t('page.qc_inspections.source_goods_receipt')}
                            </SelectItem>
                            <SelectItem value="production_order">
                                {t(
                                    'page.qc_inspections.source_production_order',
                                )}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.source')}
                    htmlFor="qc-inspection-source"
                >
                    <AsyncSelect<SourceOption>
                        value={form.source_id}
                        onValueChange={(value) => set('source_id', value)}
                        url={sourceUrl}
                        label={t('page.qc_inspections.source')}
                        labelFn={(source) =>
                            source.gr_number ??
                            source.order_number ??
                            String(source.id)
                        }
                        placeholder={t('page.qc_inspections.select_source')}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.product')}
                    htmlFor="qc-inspection-product"
                >
                    <AsyncSelect<CodedOption>
                        value={form.product_id}
                        onValueChange={(value) => {
                            set('product_id', value);
                            set('product_lot_id', '');
                        }}
                        url="/api/products"
                        label={t('page.qc_inspections.product')}
                        labelFn={(product) =>
                            `${product.code} — ${product.name}`
                        }
                        placeholder={t('page.qc_inspections.select_product')}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.lot')}
                    htmlFor="qc-inspection-lot"
                >
                    <AsyncSelect<LotOption>
                        value={form.product_lot_id}
                        onValueChange={(value) => set('product_lot_id', value)}
                        url={lotUrl}
                        label={t('page.qc_inspections.lot')}
                        labelFn={(lot) => lot.lot_number}
                        placeholder={t('page.qc_inspections.no_lot')}
                        leadingOption={{
                            value: '',
                            label: t('page.qc_inspections.no_lot'),
                        }}
                        disabled={form.product_id === ''}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.inspected_qty')}
                    htmlFor="qc-inspection-inspected-qty"
                >
                    <Input
                        id="qc-inspection-inspected-qty"
                        inputMode="decimal"
                        value={form.inspected_qty}
                        onChange={(event) =>
                            set('inspected_qty', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.passed_qty')}
                    htmlFor="qc-inspection-passed-qty"
                >
                    <Input
                        id="qc-inspection-passed-qty"
                        inputMode="decimal"
                        value={form.passed_qty}
                        onChange={(event) =>
                            set('passed_qty', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.failed_qty')}
                    htmlFor="qc-inspection-failed-qty"
                >
                    <Input
                        id="qc-inspection-failed-qty"
                        inputMode="decimal"
                        value={form.failed_qty}
                        onChange={(event) =>
                            set('failed_qty', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.notes')}
                    htmlFor="qc-inspection-notes"
                    className="sm:col-span-2"
                >
                    <Textarea
                        id="qc-inspection-notes"
                        value={form.notes}
                        onChange={(event) => set('notes', event.target.value)}
                        rows={2}
                        maxLength={2000}
                    />
                </ManufacturingField>
            </div>
        </ManufacturingFormDialog>
    );
}
