'use client';

import { useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';

import type { OvertimeRule, WorkShiftOption } from './types';

const ALL_SHIFTS = 'all';
const MULTIPLIER_MIN = 1;
const MULTIPLIER_MAX = 9.9999;

type MultiplierKey = 'weekday' | 'weekend' | 'holiday';

const MULTIPLIER_FIELDS: ReadonlyArray<{
    key: MultiplierKey;
    labelKey: 'field.weekday' | 'field.weekend' | 'field.holiday';
}> = [
    { key: 'weekday', labelKey: 'field.weekday' },
    { key: 'weekend', labelKey: 'field.weekend' },
    { key: 'holiday', labelKey: 'field.holiday' },
];

type FormState = {
    workShiftId: string;
    weekday: string;
    weekend: string;
    holiday: string;
    minMinutes: string;
    isActive: boolean;
};

function initialForm(record: OvertimeRule | null): FormState {
    return {
        workShiftId:
            record?.work_shift_id === null || record === null
                ? ALL_SHIFTS
                : String(record.work_shift_id),
        weekday: record?.weekday_multiplier ?? '1.5',
        weekend: record?.weekend_multiplier ?? '2',
        holiday: record?.holiday_multiplier ?? '3',
        minMinutes: record ? String(record.min_minutes) : '0',
        isActive: record?.is_active ?? true,
    };
}

function isValidMultiplier(value: string): boolean {
    const numeric = Number(value);

    return (
        value.trim() !== '' &&
        Number.isFinite(numeric) &&
        numeric >= MULTIPLIER_MIN &&
        numeric <= MULTIPLIER_MAX
    );
}

export function OvertimeRuleFormDialog({
    record,
    shifts,
    isSaving,
    onClose,
    onSubmit,
}: {
    record: OvertimeRule | null;
    shifts: WorkShiftOption[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}) {
    const { t } = useTranslation();
    const [form, setForm] = useState<FormState>(() => initialForm(record));

    const multipliersValid =
        isValidMultiplier(form.weekday) &&
        isValidMultiplier(form.weekend) &&
        isValidMultiplier(form.holiday);

    const minutes = Number(form.minMinutes);
    const minutesValid =
        Number.isInteger(minutes) && minutes >= 0 && minutes <= 720;

    const submit = () => {
        if (!multipliersValid || !minutesValid) {
            return;
        }

        onSubmit({
            work_shift_id:
                form.workShiftId === ALL_SHIFTS
                    ? null
                    : Number(form.workShiftId),
            weekday_multiplier: Number(form.weekday),
            weekend_multiplier: Number(form.weekend),
            holiday_multiplier: Number(form.holiday),
            min_minutes: minutes,
            is_active: form.isActive,
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('shift_scheduling.overtime.edit')
                            : t('shift_scheduling.overtime.add')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('shift_scheduling.overtime.description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4">
                    <div className="space-y-2">
                        <Label>
                            {t('shift_scheduling.overtime.field.shift')}
                        </Label>
                        <Select
                            value={form.workShiftId}
                            onValueChange={(value) =>
                                setForm({ ...form, workShiftId: value })
                            }
                            disabled={isSaving}
                        >
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_SHIFTS}>
                                    {t('shift_scheduling.overtime.all_shifts')}
                                </SelectItem>
                                {shifts.map((shift) => (
                                    <SelectItem
                                        key={shift.id}
                                        value={String(shift.id)}
                                    >
                                        {shift.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-3">
                        {MULTIPLIER_FIELDS.map(({ key, labelKey }) => (
                            <div key={key} className="space-y-2">
                                <Label htmlFor={`overtime-${key}`}>
                                    {t(`shift_scheduling.overtime.${labelKey}`)}
                                </Label>
                                <Input
                                    id={`overtime-${key}`}
                                    type="number"
                                    step="0.0001"
                                    min={MULTIPLIER_MIN}
                                    max={MULTIPLIER_MAX}
                                    value={form[key]}
                                    onChange={(event) =>
                                        setForm({
                                            ...form,
                                            [key]: event.target.value,
                                        })
                                    }
                                    aria-invalid={!isValidMultiplier(form[key])}
                                />
                            </div>
                        ))}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="overtime-min-minutes">
                            {t('shift_scheduling.overtime.field.min_minutes')}
                        </Label>
                        <Input
                            id="overtime-min-minutes"
                            type="number"
                            min={0}
                            max={720}
                            value={form.minMinutes}
                            onChange={(event) =>
                                setForm({
                                    ...form,
                                    minMinutes: event.target.value,
                                })
                            }
                            aria-invalid={!minutesValid}
                        />
                    </div>

                    <div className="flex items-center justify-between rounded-md border p-3">
                        <Label htmlFor="overtime-active">
                            {t('shift_scheduling.common.active')}
                        </Label>
                        <Switch
                            id="overtime-active"
                            checked={form.isActive}
                            onCheckedChange={(checked) =>
                                setForm({ ...form, isActive: checked })
                            }
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('shift_scheduling.common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={submit}
                        disabled={
                            isSaving || !multipliersValid || !minutesValid
                        }
                    >
                        {t('shift_scheduling.common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
