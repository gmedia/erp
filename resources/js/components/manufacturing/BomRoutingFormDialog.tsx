'use client';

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
import axios from '@/lib/axios';
import type {
    BomRouting,
    ManufacturingPaginatedResponse,
    WorkCenter,
} from '@/types/manufacturing-advanced';
import type { BomItem } from '@/types/manufacturing-bom';
import { useQuery } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';

import { buildBomLineOptions } from './bom-routing-options';
import {
    ManufacturingField,
    ManufacturingFormDialog,
    ManufacturingSection,
} from './manufacturing-ui';

type OperationFormState = {
    key: string;
    sequence: string;
    work_center_id: string;
    operation_name: string;
    setup_minutes: string;
    run_minutes_per_unit: string;
    notes: string;
};

type BomRoutingFormState = {
    code: string;
    name: string;
    bill_of_material_id: string;
    is_default: boolean;
    is_active: boolean;
    notes: string;
    operations: OperationFormState[];
};

let operationKeySequence = 0;

function nextOperationKey(): string {
    operationKeySequence += 1;

    return `operation-${operationKeySequence}`;
}

function emptyOperation(sequence: number): OperationFormState {
    return {
        key: nextOperationKey(),
        sequence: String(sequence),
        work_center_id: '',
        operation_name: '',
        setup_minutes: '0',
        run_minutes_per_unit: '0',
        notes: '',
    };
}

function initialState(record: BomRouting | null): BomRoutingFormState {
    return {
        code: record?.code ?? '',
        name: record?.name ?? '',
        bill_of_material_id:
            record === null ? '' : String(record.bill_of_material_id),
        is_default: record?.is_default ?? false,
        is_active: record?.is_active ?? true,
        notes: record?.notes ?? '',
        operations:
            record === null || record.operations.length === 0
                ? [emptyOperation(1)]
                : [...record.operations]
                      .sort((left, right) => left.sequence - right.sequence)
                      .map((operation) => ({
                          key: nextOperationKey(),
                          sequence: String(operation.sequence),
                          work_center_id: String(operation.work_center_id),
                          operation_name: operation.operation_name,
                          setup_minutes: operation.setup_minutes,
                          run_minutes_per_unit: operation.run_minutes_per_unit,
                          notes: operation.notes ?? '',
                      })),
    };
}

export function BomRoutingFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: BomRouting | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<BomRoutingFormState>(() =>
        initialState(record),
    );

    const bomsQuery = useQuery({
        queryKey: ['bom-routing-bom-lines'],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<BomItem>
            >('/api/boms', { params: { per_page: 200 } });

            return data.data;
        },
    });

    const workCentersQuery = useQuery({
        queryKey: ['bom-routing-work-centers'],
        queryFn: async () => {
            const { data } = await axios.get<
                ManufacturingPaginatedResponse<WorkCenter>
            >('/api/work-centers', {
                params: { per_page: 100, is_active: 1 },
            });

            return data.data;
        },
    });

    const lineOptions = useMemo(
        () => buildBomLineOptions(bomsQuery.data ?? []),
        [bomsQuery.data],
    );

    const currentLineLabel = useMemo(() => {
        if (record === null) {
            return '';
        }

        return (
            lineOptions.find(
                (option) => option.id === record.bill_of_material_id,
            )?.label ?? `#${record.bill_of_material_id}`
        );
    }, [lineOptions, record]);

    const set = <K extends keyof BomRoutingFormState>(
        key: K,
        value: BomRoutingFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const setOperation = <K extends keyof OperationFormState>(
        index: number,
        key: K,
        value: OperationFormState[K],
    ) => {
        setForm((previous) => ({
            ...previous,
            operations: previous.operations.map((operation, operationIndex) =>
                operationIndex === index
                    ? { ...operation, [key]: value }
                    : operation,
            ),
        }));
    };

    const addOperation = () => {
        setForm((previous) => ({
            ...previous,
            operations: [
                ...previous.operations,
                emptyOperation(previous.operations.length + 1),
            ],
        }));
    };

    const removeOperation = (index: number) => {
        setForm((previous) => ({
            ...previous,
            operations: previous.operations.filter(
                (_, operationIndex) => operationIndex !== index,
            ),
        }));
    };

    const operationsComplete = form.operations.every(
        (operation) =>
            operation.work_center_id !== '' &&
            operation.operation_name.trim() !== '',
    );

    const canSubmit =
        form.code.trim() !== '' &&
        form.name.trim() !== '' &&
        form.operations.length > 0 &&
        operationsComplete &&
        (record !== null || form.bill_of_material_id !== '');

    const buildPayload = (): Record<string, unknown> => ({
        code: form.code.trim(),
        name: form.name.trim(),
        is_default: form.is_default,
        is_active: form.is_active,
        notes: form.notes.trim() === '' ? null : form.notes,
        ...(record === null
            ? { bill_of_material_id: Number(form.bill_of_material_id) }
            : {}),
        operations: form.operations.map((operation, index) => ({
            sequence: Number(operation.sequence || index + 1),
            work_center_id: Number(operation.work_center_id),
            operation_name: operation.operation_name.trim(),
            setup_minutes: operation.setup_minutes.trim() || '0',
            run_minutes_per_unit: operation.run_minutes_per_unit.trim() || '0',
            notes: operation.notes.trim() === '' ? null : operation.notes,
        })),
    });

    return (
        <ManufacturingFormDialog
            title={
                record === null
                    ? t('page.bom_routings.add')
                    : t('page.bom_routings.edit')
            }
            description={t('page.bom_routings.form_description')}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="xl"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.bom_routings.code')}
                    htmlFor="bom-routing-code"
                >
                    <Input
                        id="bom-routing-code"
                        value={form.code}
                        onChange={(event) => set('code', event.target.value)}
                        maxLength={40}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.bom_routings.name')}
                    htmlFor="bom-routing-name"
                >
                    <Input
                        id="bom-routing-name"
                        value={form.name}
                        onChange={(event) => set('name', event.target.value)}
                        maxLength={150}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.bom_routings.bom_line')}
                    htmlFor="bom-routing-bom-line"
                    className="sm:col-span-2"
                >
                    {record === null ? (
                        <Select
                            value={form.bill_of_material_id}
                            onValueChange={(value) =>
                                set('bill_of_material_id', value)
                            }
                        >
                            <SelectTrigger id="bom-routing-bom-line">
                                <SelectValue
                                    placeholder={t(
                                        'page.bom_routings.select_bom_line',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                {lineOptions.map((option) => (
                                    <SelectItem
                                        key={option.id}
                                        value={String(option.id)}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    ) : (
                        <Input value={currentLineLabel} disabled readOnly />
                    )}
                    {record === null && lineOptions.length === 0 ? (
                        <p className="text-xs text-muted-foreground">
                            {t('page.bom_routings.no_active_bom')}
                        </p>
                    ) : null}
                </ManufacturingField>
                <div className="flex items-center justify-between gap-3 rounded-md border p-3">
                    <div>
                        <p className="text-sm font-medium">
                            {t('page.bom_routings.is_default')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('page.bom_routings.is_default_hint')}
                        </p>
                    </div>
                    <Switch
                        checked={form.is_default}
                        onCheckedChange={(checked) =>
                            set('is_default', checked)
                        }
                    />
                </div>
                <div className="flex items-center justify-between gap-3 rounded-md border p-3">
                    <div>
                        <p className="text-sm font-medium">
                            {t('page.bom_routings.is_active')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('page.bom_routings.is_active_hint')}
                        </p>
                    </div>
                    <Switch
                        checked={form.is_active}
                        onCheckedChange={(checked) => set('is_active', checked)}
                    />
                </div>
                <ManufacturingField
                    label={t('page.bom_routings.notes')}
                    htmlFor="bom-routing-notes"
                    className="sm:col-span-2"
                >
                    <Textarea
                        id="bom-routing-notes"
                        value={form.notes}
                        onChange={(event) => set('notes', event.target.value)}
                        rows={2}
                        maxLength={5000}
                    />
                </ManufacturingField>
            </div>

            <ManufacturingSection
                title={t('page.bom_routings.operations')}
                description={t('page.bom_routings.operations_hint')}
                actions={
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={addOperation}
                    >
                        <Plus className="size-3.5" />
                        {t('page.bom_routings.add_operation')}
                    </Button>
                }
            >
                <div className="space-y-2">
                    {form.operations.map((operation, index) => (
                        <div
                            key={operation.key}
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-12"
                        >
                            <div className="sm:col-span-1">
                                <Input
                                    aria-label={t(
                                        'page.bom_routings.operation_sequence',
                                    )}
                                    inputMode="numeric"
                                    value={operation.sequence}
                                    onChange={(event) =>
                                        setOperation(
                                            index,
                                            'sequence',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-3">
                                <Select
                                    value={operation.work_center_id}
                                    onValueChange={(value) =>
                                        setOperation(
                                            index,
                                            'work_center_id',
                                            value,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        aria-label={t(
                                            'page.bom_routings.work_center',
                                        )}
                                    >
                                        <SelectValue
                                            placeholder={t(
                                                'page.bom_routings.select_work_center',
                                            )}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(workCentersQuery.data ?? []).map(
                                            (center) => (
                                                <SelectItem
                                                    key={center.id}
                                                    value={String(center.id)}
                                                >
                                                    {center.code} —{' '}
                                                    {center.name}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="sm:col-span-3">
                                <Input
                                    aria-label={t(
                                        'page.bom_routings.operation_name',
                                    )}
                                    placeholder={t(
                                        'page.bom_routings.operation_name',
                                    )}
                                    value={operation.operation_name}
                                    onChange={(event) =>
                                        setOperation(
                                            index,
                                            'operation_name',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={150}
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.bom_routings.setup_minutes',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.bom_routings.setup_minutes',
                                    )}
                                    value={operation.setup_minutes}
                                    onChange={(event) =>
                                        setOperation(
                                            index,
                                            'setup_minutes',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <Input
                                    aria-label={t(
                                        'page.bom_routings.run_minutes_per_unit',
                                    )}
                                    inputMode="decimal"
                                    placeholder={t(
                                        'page.bom_routings.run_minutes_per_unit',
                                    )}
                                    value={operation.run_minutes_per_unit}
                                    onChange={(event) =>
                                        setOperation(
                                            index,
                                            'run_minutes_per_unit',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="flex justify-end sm:col-span-1">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t(
                                        'page.bom_routings.remove_operation',
                                    )}
                                    disabled={form.operations.length === 1}
                                    onClick={() => removeOperation(index)}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        </div>
                    ))}
                </div>
            </ManufacturingSection>
        </ManufacturingFormDialog>
    );
}
