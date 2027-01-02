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
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import type { WorkCenter } from '@/types/manufacturing-advanced';
import { useState } from 'react';

import {
    ManufacturingField,
    ManufacturingFormDialog,
} from './manufacturing-ui';

type BranchOption = {
    id: number;
    name: string;
};

type WorkCenterFormState = {
    code: string;
    name: string;
    description: string;
    branch_id: string;
    capacity_hours_per_day: string;
    working_days_per_week: string;
    efficiency_pct: string;
    setup_rate_per_hour: string;
    run_rate_per_hour: string;
    overhead_rate_per_hour: string;
    is_active: boolean;
};

function initialState(record: WorkCenter | null): WorkCenterFormState {
    return {
        code: record?.code ?? '',
        name: record?.name ?? '',
        description: record?.description ?? '',
        branch_id:
            record?.branch_id === null || record?.branch_id === undefined
                ? ''
                : String(record.branch_id),
        capacity_hours_per_day: record?.capacity_hours_per_day ?? '8',
        working_days_per_week: String(record?.working_days_per_week ?? 5),
        efficiency_pct: record?.efficiency_pct ?? '100',
        setup_rate_per_hour: record?.setup_rate_per_hour ?? '0',
        run_rate_per_hour: record?.run_rate_per_hour ?? '0',
        overhead_rate_per_hour: record?.overhead_rate_per_hour ?? '0',
        is_active: record?.is_active ?? true,
    };
}

function optionalDecimal(value: string): string | null {
    const trimmed = value.trim();

    return trimmed === '' ? null : trimmed;
}

export function WorkCenterFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: WorkCenter | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<WorkCenterFormState>(() =>
        initialState(record),
    );

    const set = <K extends keyof WorkCenterFormState>(
        key: K,
        value: WorkCenterFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const canSubmit =
        form.code.trim() !== '' &&
        form.name.trim() !== '' &&
        form.capacity_hours_per_day.trim() !== '' &&
        form.efficiency_pct.trim() !== '';

    const buildPayload = (): Record<string, unknown> => ({
        code: form.code.trim(),
        name: form.name.trim(),
        description: form.description.trim() === '' ? null : form.description,
        branch_id: form.branch_id === '' ? null : Number(form.branch_id),
        capacity_hours_per_day: form.capacity_hours_per_day.trim(),
        working_days_per_week: Number(form.working_days_per_week),
        efficiency_pct: form.efficiency_pct.trim(),
        setup_rate_per_hour: optionalDecimal(form.setup_rate_per_hour),
        run_rate_per_hour: optionalDecimal(form.run_rate_per_hour),
        overhead_rate_per_hour: optionalDecimal(form.overhead_rate_per_hour),
        is_active: form.is_active,
    });

    return (
        <ManufacturingFormDialog
            title={
                record === null
                    ? t('page.work_centers.add')
                    : t('page.work_centers.edit')
            }
            description={t('page.work_centers.form_description')}
            isSaving={isSaving}
            canSubmit={canSubmit}
            onClose={onClose}
            onSubmit={() => onSubmit(buildPayload())}
            size="lg"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <ManufacturingField
                    label={t('page.work_centers.code')}
                    htmlFor="work-center-code"
                >
                    <Input
                        id="work-center-code"
                        value={form.code}
                        onChange={(event) => set('code', event.target.value)}
                        maxLength={40}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.name')}
                    htmlFor="work-center-name"
                >
                    <Input
                        id="work-center-name"
                        value={form.name}
                        onChange={(event) => set('name', event.target.value)}
                        maxLength={150}
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.branch')}
                    htmlFor="work-center-branch"
                >
                    <AsyncSelect<BranchOption>
                        value={form.branch_id}
                        onValueChange={(value) => set('branch_id', value)}
                        url="/api/branches"
                        label={t('page.work_centers.branch')}
                        labelFn={(branch) => branch.name}
                        placeholder={t('page.work_centers.branch_company_wide')}
                        leadingOption={{
                            value: '',
                            label: t('page.work_centers.branch_company_wide'),
                        }}
                        initialLabel={record?.branch?.name}
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.working_days_per_week')}
                    htmlFor="work-center-working-days"
                >
                    <Select
                        value={form.working_days_per_week}
                        onValueChange={(value) =>
                            set('working_days_per_week', value)
                        }
                    >
                        <SelectTrigger id="work-center-working-days">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {[5, 6, 7].map((days) => (
                                <SelectItem key={days} value={String(days)}>
                                    {t('page.work_centers.days_value', {
                                        days: String(days),
                                    })}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.capacity_hours_per_day')}
                    htmlFor="work-center-capacity"
                >
                    <Input
                        id="work-center-capacity"
                        inputMode="decimal"
                        value={form.capacity_hours_per_day}
                        onChange={(event) =>
                            set('capacity_hours_per_day', event.target.value)
                        }
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.efficiency_pct')}
                    htmlFor="work-center-efficiency"
                >
                    <Input
                        id="work-center-efficiency"
                        inputMode="decimal"
                        value={form.efficiency_pct}
                        onChange={(event) =>
                            set('efficiency_pct', event.target.value)
                        }
                        required
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.setup_rate_per_hour')}
                    htmlFor="work-center-setup-rate"
                >
                    <Input
                        id="work-center-setup-rate"
                        inputMode="decimal"
                        value={form.setup_rate_per_hour}
                        onChange={(event) =>
                            set('setup_rate_per_hour', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.run_rate_per_hour')}
                    htmlFor="work-center-run-rate"
                >
                    <Input
                        id="work-center-run-rate"
                        inputMode="decimal"
                        value={form.run_rate_per_hour}
                        onChange={(event) =>
                            set('run_rate_per_hour', event.target.value)
                        }
                    />
                </ManufacturingField>
                <ManufacturingField
                    label={t('page.work_centers.overhead_rate_per_hour')}
                    htmlFor="work-center-overhead-rate"
                >
                    <Input
                        id="work-center-overhead-rate"
                        inputMode="decimal"
                        value={form.overhead_rate_per_hour}
                        onChange={(event) =>
                            set('overhead_rate_per_hour', event.target.value)
                        }
                    />
                </ManufacturingField>
                <div className="flex items-center justify-between gap-3 rounded-md border p-3 sm:col-span-2">
                    <div>
                        <p className="text-sm font-medium">
                            {t('page.work_centers.is_active')}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('page.work_centers.is_active_hint')}
                        </p>
                    </div>
                    <Switch
                        checked={form.is_active}
                        onCheckedChange={(checked) => set('is_active', checked)}
                    />
                </div>
                <ManufacturingField
                    label={t('page.work_centers.description_field')}
                    htmlFor="work-center-description"
                    className="sm:col-span-2"
                >
                    <Textarea
                        id="work-center-description"
                        value={form.description}
                        onChange={(event) =>
                            set('description', event.target.value)
                        }
                        rows={3}
                        maxLength={5000}
                    />
                </ManufacturingField>
            </div>
        </ManufacturingFormDialog>
    );
}
