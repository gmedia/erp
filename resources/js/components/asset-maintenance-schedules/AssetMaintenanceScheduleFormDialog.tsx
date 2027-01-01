'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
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
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';
import {
    MAINTENANCE_FREQUENCIES,
    MAINTENANCE_SCHEDULES_ENDPOINT,
    MAINTENANCE_TYPES,
    type AssetMaintenanceSchedule,
    type MaintenanceFrequency,
    type MaintenanceType,
} from './types';

interface AssetOption {
    id: number;
    ulid: string;
    asset_code: string;
    name: string;
}

interface EmployeeOption {
    id: number;
    employee_id: string;
    name: string;
}

interface FormValues {
    asset_id: string;
    title: string;
    maintenance_type: MaintenanceType;
    frequency: MaintenanceFrequency;
    interval_days: string;
    next_due_date: string;
    estimated_cost: string;
    assigned_to_employee_id: string;
    notes: string;
    is_active: boolean;
}

function defaultDueDate(): string {
    const date = new Date();
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

export function AssetMaintenanceScheduleFormDialog({
    schedule,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    schedule?: AssetMaintenanceSchedule | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [values, setValues] = useState<FormValues>(() => ({
        asset_id: schedule ? String(schedule.asset_id) : '',
        title: schedule?.title ?? '',
        maintenance_type: schedule?.maintenance_type ?? 'preventive',
        frequency: schedule?.frequency ?? 'monthly',
        interval_days:
            schedule?.interval_days !== null &&
            schedule?.interval_days !== undefined
                ? String(schedule.interval_days)
                : '',
        next_due_date: schedule?.next_due_date ?? defaultDueDate(),
        estimated_cost: schedule?.estimated_cost ?? '',
        assigned_to_employee_id: schedule?.assigned_to_employee_id
            ? String(schedule.assigned_to_employee_id)
            : '',
        notes: schedule?.notes ?? '',
        is_active: schedule?.is_active ?? true,
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    const setField = <K extends keyof FormValues>(
        key: K,
        value: FormValues[K],
    ) => {
        setValues((prev) => ({ ...prev, [key]: value }));
        setErrors((prev) => {
            if (!prev[key]) return prev;
            const next = { ...prev };
            delete next[key];
            return next;
        });
    };

    const handleSubmit = async () => {
        setErrors({});
        setFormError(null);

        const payload: Record<string, unknown> = {
            asset_id: values.asset_id ? Number(values.asset_id) : '',
            title: values.title.trim(),
            maintenance_type: values.maintenance_type,
            frequency: values.frequency,
            interval_days:
                values.frequency === 'custom_days' && values.interval_days
                    ? Number(values.interval_days)
                    : null,
            next_due_date: values.next_due_date,
            estimated_cost:
                values.estimated_cost.trim() === ''
                    ? null
                    : Number(values.estimated_cost),
            assigned_to_employee_id: values.assigned_to_employee_id
                ? Number(values.assigned_to_employee_id)
                : null,
            notes: values.notes.trim() === '' ? null : values.notes.trim(),
            is_active: values.is_active,
        };

        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            const parsed = parseApiError(error);
            setErrors(mapFirstValidationErrors(error));
            setFormError(
                Object.keys(parsed.details ?? {}).length === 0
                    ? parsed.message
                    : null,
            );
        }
    };

    const initialAssetLabel = schedule?.asset
        ? `${schedule.asset.asset_code} ${schedule.asset.name}`.trim()
        : undefined;
    const initialEmployeeLabel = schedule?.assigned_to_employee
        ? `${schedule.assigned_to_employee.employee_id} ${schedule.assigned_to_employee.name}`.trim()
        : undefined;

    return (
        <FinanceFormDialog
            title={
                schedule
                    ? t('asset_maintenance_schedule.form.edit_title')
                    : t('asset_maintenance_schedule.form.create_title')
            }
            description={
                schedule
                    ? t('asset_maintenance_schedule.form.edit_description')
                    : t('asset_maintenance_schedule.form.create_description')
            }
            submitLabel={t('asset_maintenance_schedule.action.save')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={() => {
                void handleSubmit();
            }}
            size="lg"
        >
            <FinanceFormError message={formError} />

            <FinanceField
                label={t('asset_maintenance_schedule.form.asset')}
                error={errors.asset_id}
            >
                <AsyncSelect<AssetOption>
                    url={`${MAINTENANCE_SCHEDULES_ENDPOINT}/assets`}
                    value={values.asset_id}
                    onValueChange={(value) => setField('asset_id', value)}
                    initialLabel={initialAssetLabel}
                    label={t('asset_maintenance_schedule.form.asset')}
                    placeholder={t(
                        'asset_maintenance_schedule.form.asset_placeholder',
                    )}
                    labelFn={(item) => `${item.asset_code} ${item.name}`.trim()}
                />
            </FinanceField>

            <FinanceField
                label={t('asset_maintenance_schedule.form.title')}
                htmlFor="schedule-title"
                error={errors.title}
            >
                <Input
                    id="schedule-title"
                    value={values.title}
                    onChange={(event) => setField('title', event.target.value)}
                    placeholder={t(
                        'asset_maintenance_schedule.form.title_placeholder',
                    )}
                    aria-invalid={errors.title ? true : undefined}
                />
            </FinanceField>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t(
                        'asset_maintenance_schedule.form.maintenance_type',
                    )}
                    htmlFor="schedule-type"
                    error={errors.maintenance_type}
                >
                    <Select
                        value={values.maintenance_type}
                        onValueChange={(value) =>
                            setField(
                                'maintenance_type',
                                value as MaintenanceType,
                            )
                        }
                    >
                        <SelectTrigger id="schedule-type" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {MAINTENANCE_TYPES.map((type) => (
                                <SelectItem key={type} value={type}>
                                    {t(
                                        `asset_maintenance_schedule.type.${type}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={t('asset_maintenance_schedule.form.frequency')}
                    htmlFor="schedule-frequency"
                    error={errors.frequency}
                >
                    <Select
                        value={values.frequency}
                        onValueChange={(value) =>
                            setField('frequency', value as MaintenanceFrequency)
                        }
                    >
                        <SelectTrigger
                            id="schedule-frequency"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {MAINTENANCE_FREQUENCIES.map((frequency) => (
                                <SelectItem key={frequency} value={frequency}>
                                    {t(
                                        `asset_maintenance_schedule.frequency.${frequency}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('asset_maintenance_schedule.form.next_due_date')}
                    htmlFor="schedule-next-due-date"
                    error={errors.next_due_date}
                >
                    <Input
                        id="schedule-next-due-date"
                        type="date"
                        value={values.next_due_date}
                        onChange={(event) =>
                            setField('next_due_date', event.target.value)
                        }
                        aria-invalid={errors.next_due_date ? true : undefined}
                    />
                </FinanceField>

                {values.frequency === 'custom_days' ? (
                    <FinanceField
                        label={t(
                            'asset_maintenance_schedule.form.interval_days',
                        )}
                        htmlFor="schedule-interval-days"
                        hint={t(
                            'asset_maintenance_schedule.form.interval_days_hint',
                        )}
                        error={errors.interval_days}
                    >
                        <Input
                            id="schedule-interval-days"
                            type="number"
                            min={1}
                            max={3650}
                            value={values.interval_days}
                            onChange={(event) =>
                                setField('interval_days', event.target.value)
                            }
                            aria-invalid={
                                errors.interval_days ? true : undefined
                            }
                        />
                    </FinanceField>
                ) : (
                    <FinanceField
                        label={t(
                            'asset_maintenance_schedule.form.estimated_cost',
                        )}
                        htmlFor="schedule-estimated-cost"
                        error={errors.estimated_cost}
                    >
                        <Input
                            id="schedule-estimated-cost"
                            type="number"
                            min={0}
                            step="0.01"
                            value={values.estimated_cost}
                            onChange={(event) =>
                                setField('estimated_cost', event.target.value)
                            }
                            aria-invalid={
                                errors.estimated_cost ? true : undefined
                            }
                        />
                    </FinanceField>
                )}
            </div>

            {values.frequency === 'custom_days' ? (
                <FinanceField
                    label={t('asset_maintenance_schedule.form.estimated_cost')}
                    htmlFor="schedule-estimated-cost-custom"
                    error={errors.estimated_cost}
                >
                    <Input
                        id="schedule-estimated-cost-custom"
                        type="number"
                        min={0}
                        step="0.01"
                        value={values.estimated_cost}
                        onChange={(event) =>
                            setField('estimated_cost', event.target.value)
                        }
                        aria-invalid={errors.estimated_cost ? true : undefined}
                    />
                </FinanceField>
            ) : null}

            <FinanceField
                label={t('asset_maintenance_schedule.form.assignee')}
                error={errors.assigned_to_employee_id}
            >
                <div className="flex items-center gap-2">
                    <div className="min-w-0 flex-1">
                        <AsyncSelect<EmployeeOption>
                            key={
                                values.assigned_to_employee_id === ''
                                    ? 'unassigned'
                                    : 'assigned'
                            }
                            url={`${MAINTENANCE_SCHEDULES_ENDPOINT}/employees`}
                            value={values.assigned_to_employee_id}
                            onValueChange={(value) =>
                                setField('assigned_to_employee_id', value)
                            }
                            initialLabel={initialEmployeeLabel}
                            label={t(
                                'asset_maintenance_schedule.form.assignee',
                            )}
                            placeholder={t(
                                'asset_maintenance_schedule.form.assignee_placeholder',
                            )}
                            labelFn={(item) =>
                                `${item.employee_id} ${item.name}`.trim()
                            }
                        />
                    </div>
                    {values.assigned_to_employee_id ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                setField('assigned_to_employee_id', '')
                            }
                        >
                            {t('asset_maintenance_schedule.action.cancel')}
                        </Button>
                    ) : null}
                </div>
            </FinanceField>

            <FinanceTextareaField
                id="schedule-notes"
                label={t('asset_maintenance_schedule.form.notes')}
                value={values.notes}
                onChange={(value) => setField('notes', value)}
                placeholder={t(
                    'asset_maintenance_schedule.form.notes_placeholder',
                )}
                error={errors.notes}
            />

            <div className="flex items-center justify-between rounded-md border border-border px-3 py-2">
                <label
                    htmlFor="schedule-is-active"
                    className="text-sm font-medium text-foreground"
                >
                    {t('asset_maintenance_schedule.form.is_active')}
                </label>
                <Switch
                    id="schedule-is-active"
                    checked={values.is_active}
                    onCheckedChange={(checked) =>
                        setField('is_active', checked)
                    }
                />
            </div>
        </FinanceFormDialog>
    );
}
