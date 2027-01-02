'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import type { QcInspectionPlan } from '@/types/manufacturing-advanced';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

import {
    ManufacturingField,
    ManufacturingFormDialog,
    ManufacturingSection,
} from './manufacturing-ui';

type Option = {
    id: number;
    name: string;
};

type CodedOption = Option & {
    code: string;
};

type CriterionState = {
    key: string;
    label: string;
    required: boolean;
};

type QcPlanFormState = {
    code: string;
    name: string;
    stage: string;
    product_id: string;
    product_category_id: string;
    is_active: boolean;
    notes: string;
    criteria: CriterionState[];
};

let criterionKeySequence = 0;

function nextCriterionKey(): string {
    criterionKeySequence += 1;

    return `criterion-${criterionKeySequence}`;
}

function emptyCriterion(): CriterionState {
    return {
        key: nextCriterionKey(),
        label: '',
        required: true,
    };
}

function initialState(record: QcInspectionPlan | null): QcPlanFormState {
    return {
        code: record?.code ?? '',
        name: record?.name ?? '',
        stage: record?.stage ?? 'incoming',
        product_id:
            record?.product_id === null || record?.product_id === undefined
                ? ''
                : String(record.product_id),
        product_category_id:
            record?.product_category_id === null ||
            record?.product_category_id === undefined
                ? ''
                : String(record.product_category_id),
        is_active: record?.is_active ?? true,
        notes: record?.notes ?? '',
        criteria:
            record === null || record.criteria.length === 0
                ? [emptyCriterion()]
                : record.criteria.map((criterion) => ({
                      key: nextCriterionKey(),
                      label: criterion.label,
                      required: criterion.required ?? false,
                  })),
    };
}

export function QcPlanFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: QcInspectionPlan | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<QcPlanFormState>(() =>
        initialState(record),
    );

    const set = <K extends keyof QcPlanFormState>(
        key: K,
        value: QcPlanFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const setCriterion = <K extends keyof CriterionState>(
        index: number,
        key: K,
        value: CriterionState[K],
    ) => {
        setForm((previous) => ({
            ...previous,
            criteria: previous.criteria.map((criterion, criterionIndex) =>
                criterionIndex === index
                    ? { ...criterion, [key]: value }
                    : criterion,
            ),
        }));
    };

    const addCriterion = () => {
        setForm((previous) => ({
            ...previous,
            criteria: [...previous.criteria, emptyCriterion()],
        }));
    };

    const removeCriterion = (index: number) => {
        setForm((previous) => ({
            ...previous,
            criteria: previous.criteria.filter(
                (_, criterionIndex) => criterionIndex !== index,
            ),
        }));
    };

    const criteria = form.criteria
        .map((criterion) => ({
            label: criterion.label.trim(),
            required: criterion.required,
        }))
        .filter((criterion) => criterion.label !== '');

    const canSubmit = form.code.trim() !== '' && form.name.trim() !== '';

    const buildPayload = (): Record<string, unknown> => ({
        code: form.code.trim(),
        name: form.name.trim(),
        stage: form.stage,
        product_id: form.product_id === '' ? null : Number(form.product_id),
        product_category_id:
            form.product_category_id === ''
                ? null
                : Number(form.product_category_id),
        criteria,
        is_active: form.is_active,
        notes: form.notes.trim() === '' ? null : form.notes,
    });

    return (
        <ManufacturingFormDialog
            title={
                record === null
                    ? t('page.qc_inspections.add_plan')
                    : t('page.qc_inspections.edit_plan')
            }
            description={t('page.qc_inspections.plan_form_description')}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="lg"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.qc_inspections.plan_code')}
                    htmlFor="qc-plan-code"
                >
                    <Input
                        id="qc-plan-code"
                        value={form.code}
                        onChange={(event) => set('code', event.target.value)}
                        maxLength={40}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.plan_name')}
                    htmlFor="qc-plan-name"
                >
                    <Input
                        id="qc-plan-name"
                        value={form.name}
                        onChange={(event) => set('name', event.target.value)}
                        maxLength={150}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.stage')}
                    htmlFor="qc-plan-stage"
                >
                    <Select
                        value={form.stage}
                        onValueChange={(value) => set('stage', value)}
                    >
                        <SelectTrigger id="qc-plan-stage">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="incoming">
                                {t('page.qc_inspections.stage_incoming')}
                            </SelectItem>
                            <SelectItem value="in_process">
                                {t('page.qc_inspections.stage_in_process')}
                            </SelectItem>
                            <SelectItem value="final">
                                {t('page.qc_inspections.stage_final')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.product')}
                    htmlFor="qc-plan-product"
                >
                    <AsyncSelect<CodedOption>
                        value={form.product_id}
                        onValueChange={(value) => set('product_id', value)}
                        url="/api/products"
                        label={t('page.qc_inspections.product')}
                        labelFn={(product) =>
                            `${product.code} — ${product.name}`
                        }
                        placeholder={t('page.qc_inspections.any_product')}
                        leadingOption={{
                            value: '',
                            label: t('page.qc_inspections.any_product'),
                        }}
                        initialLabel={record?.product?.name}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.qc_inspections.category')}
                    htmlFor="qc-plan-category"
                >
                    <AsyncSelect<Option>
                        value={form.product_category_id}
                        onValueChange={(value) =>
                            set('product_category_id', value)
                        }
                        url="/api/product-categories"
                        label={t('page.qc_inspections.category')}
                        labelFn={(category) => category.name}
                        placeholder={t('page.qc_inspections.any_category')}
                        leadingOption={{
                            value: '',
                            label: t('page.qc_inspections.any_category'),
                        }}
                        initialLabel={record?.product_category?.name}
                    />
                </ManufacturingField>
                <div className="flex items-center justify-between gap-3 rounded-md border p-3 sm:col-span-2">
                    <div>
                        <p className="text-sm font-medium">
                            {t('page.qc_inspections.is_active')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('page.qc_inspections.plan_active_hint')}
                        </p>
                    </div>
                    <Switch
                        checked={form.is_active}
                        onCheckedChange={(checked) => set('is_active', checked)}
                    />
                </div>
                <ManufacturingField
                    label={t('page.qc_inspections.notes')}
                    htmlFor="qc-plan-notes"
                    className="sm:col-span-2"
                >
                    <Textarea
                        id="qc-plan-notes"
                        value={form.notes}
                        onChange={(event) => set('notes', event.target.value)}
                        rows={2}
                        maxLength={2000}
                    />
                </ManufacturingField>
            </div>

            <ManufacturingSection
                title={t('page.qc_inspections.criteria')}
                description={t('page.qc_inspections.criteria_hint')}
                actions={
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={addCriterion}
                    >
                        <Plus className="size-3.5" />
                        {t('page.qc_inspections.add_criterion')}
                    </Button>
                }
            >
                <div className="space-y-2">
                    {form.criteria.map((criterion, index) => (
                        <div
                            key={criterion.key}
                            className="flex items-end gap-2 rounded-md border p-2"
                        >
                            <ManufacturingField
                                label={t('page.qc_inspections.criterion_label')}
                                className="flex-1"
                            >
                                <Input
                                    value={criterion.label}
                                    onChange={(event) =>
                                        setCriterion(
                                            index,
                                            'label',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={150}
                                />
                            </ManufacturingField>
                            <label className="flex items-center gap-2 pb-2 text-sm">
                                <Switch
                                    checked={criterion.required}
                                    onCheckedChange={(checked) =>
                                        setCriterion(index, 'required', checked)
                                    }
                                />
                                {t('page.qc_inspections.required')}
                            </label>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t(
                                    'page.qc_inspections.remove_criterion',
                                )}
                                disabled={form.criteria.length === 1}
                                onClick={() => removeCriterion(index)}
                            >
                                <Trash2 className="size-4" />
                            </Button>
                        </div>
                    ))}
                </div>
            </ManufacturingSection>
        </ManufacturingFormDialog>
    );
}
