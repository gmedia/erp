'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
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
import { cn } from '@/lib/utils';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { Plus, Trash2 } from 'lucide-react';
import {
    useFieldArray,
    useFormState,
    useWatch,
    type UseFormReturn,
} from 'react-hook-form';
import { useProjectTaskOptions, useWeekAttendanceHours } from './timesheet-api';
import {
    dailyTotals,
    emptyRow,
    NO_TASK,
    type TimesheetFormData,
} from './timesheet-schemas';
import {
    timesheetProjectsEndpoint,
    type TimesheetScope,
} from './timesheet-types';
import { shortDate, weekDates } from './timesheet-week';

const DAY_KEYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'] as const;
const EPSILON = 0.001;

type Form = UseFormReturn<TimesheetFormData>;

const formatHours = (value: number) =>
    formatNumberByRegionalSettings(value, { maximumFractionDigits: 2 });

function TaskSelect({
    form,
    index,
    projectUlid,
    scope,
}: Readonly<{
    form: Form;
    index: number;
    projectUlid: string;
    scope: TimesheetScope;
}>) {
    const { t } = useTranslation();
    const tasks = useProjectTaskOptions(projectUlid, scope);
    const taskLabel =
        useWatch({
            control: form.control,
            name: `rows.${index}.task_label`,
        }) ?? '';

    return (
        <FormField
            control={form.control}
            name={`rows.${index}.project_task_id`}
            render={({ field }) => (
                <FormItem className="min-w-0">
                    <FormLabel>
                        {t('page.project_timesheets.grid.task')}
                    </FormLabel>
                    <Select
                        value={field.value}
                        onValueChange={(value) => {
                            field.onChange(value);
                            const task = tasks.data?.find(
                                (item) => String(item.id) === value,
                            );
                            form.setValue(
                                `rows.${index}.task_label`,
                                task ? `${task.code} · ${task.name}` : '',
                            );
                        }}
                        disabled={projectUlid === ''}
                    >
                        <FormControl>
                            <SelectTrigger
                                aria-label={t(
                                    'page.project_timesheets.grid.task',
                                )}
                            >
                                <SelectValue />
                            </SelectTrigger>
                        </FormControl>
                        <SelectContent>
                            <SelectItem value={NO_TASK}>
                                {t('page.project_timesheets.grid.no_task')}
                            </SelectItem>
                            {tasks.data === undefined &&
                            field.value !== NO_TASK &&
                            taskLabel !== '' ? (
                                <SelectItem value={field.value}>
                                    {taskLabel}
                                </SelectItem>
                            ) : null}
                            {(tasks.data ?? []).map((task) => (
                                <SelectItem
                                    key={task.id}
                                    value={String(task.id)}
                                >
                                    {`${task.code} · ${task.name}`}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FormItem>
            )}
        />
    );
}

function GridRow({
    form,
    index,
    scope,
    canRemove,
    dates,
    onRemove,
}: Readonly<{
    form: Form;
    index: number;
    scope: TimesheetScope;
    canRemove: boolean;
    dates: string[];
    onRemove: () => void;
}>) {
    const { t } = useTranslation();
    const projectUlid =
        useWatch({
            control: form.control,
            name: `rows.${index}.project_ulid`,
        }) ?? '';
    const { errors } = useFormState({
        control: form.control,
        name: `rows.${index}.hours`,
    });
    const hoursErrors = errors.rows?.[index]?.hours;
    const hoursError = Array.isArray(hoursErrors)
        ? hoursErrors.find((cell) => cell?.message)
        : undefined;
    const projectLabel =
        useWatch({
            control: form.control,
            name: `rows.${index}.project_label`,
        }) ?? '';

    return (
        <div
            className="grid gap-3 rounded-lg border p-3"
            data-testid="timesheet-grid-row"
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <FormField
                    control={form.control}
                    name={`rows.${index}.project_id`}
                    render={({ field }) => (
                        <FormItem className="min-w-0">
                            <FormLabel>
                                {t('page.project_timesheets.grid.project')}
                            </FormLabel>
                            <FormControl>
                                <AsyncSelect<{
                                    id: number;
                                    ulid: string;
                                    project_number: string;
                                    name: string;
                                }>
                                    value={field.value || undefined}
                                    onValueChange={field.onChange}
                                    url={timesheetProjectsEndpoint(scope)}
                                    label={t(
                                        'page.project_timesheets.grid.project',
                                    )}
                                    placeholder={t(
                                        'page.project_timesheets.grid.project_placeholder',
                                    )}
                                    initialLabel={projectLabel || undefined}
                                    labelFn={(item) =>
                                        `${item.project_number} · ${item.name}`
                                    }
                                    onItemSelect={(item) => {
                                        form.setValue(
                                            `rows.${index}.project_ulid`,
                                            item.ulid,
                                        );
                                        form.setValue(
                                            `rows.${index}.project_label`,
                                            `${item.project_number} · ${item.name}`,
                                        );
                                        // Tugas milik proyek lama tidak berlaku lagi.
                                        form.setValue(
                                            `rows.${index}.project_task_id`,
                                            NO_TASK,
                                        );
                                        form.setValue(
                                            `rows.${index}.task_label`,
                                            '',
                                        );
                                    }}
                                />
                            </FormControl>
                            <FormMessage />
                        </FormItem>
                    )}
                />
                <TaskSelect
                    form={form}
                    index={index}
                    projectUlid={projectUlid}
                    scope={scope}
                />
            </div>

            <div
                className="grid grid-cols-4 gap-2 sm:grid-cols-7"
                data-testid="timesheet-grid-hours"
            >
                {DAY_KEYS.map((key, day) => (
                    <FormField
                        key={key}
                        control={form.control}
                        name={`rows.${index}.hours.${day}`}
                        render={({ field, fieldState }) => (
                            <FormItem className="min-w-0 gap-1">
                                <FormLabel className="flex flex-col items-end text-xs font-normal text-muted-foreground">
                                    <span>
                                        {t(
                                            `page.project_timesheets.day.${key}`,
                                        )}
                                    </span>
                                    <span className="tabular-nums">
                                        {shortDate(dates[day] ?? '')}
                                    </span>
                                </FormLabel>
                                <FormControl>
                                    <Input
                                        {...field}
                                        inputMode="decimal"
                                        placeholder="0"
                                        aria-invalid={fieldState.invalid}
                                        aria-label={`${t('page.project_timesheets.grid.hours')} ${t(`page.project_timesheets.day.${key}`)} ${shortDate(dates[day] ?? '')}`}
                                        className="text-right tabular-nums max-md:h-11"
                                    />
                                </FormControl>
                            </FormItem>
                        )}
                    />
                ))}
            </div>
            {hoursError?.message ? (
                <p
                    className="text-sm text-destructive"
                    role="alert"
                    data-testid="timesheet-grid-hours-error"
                >
                    {t(hoursError.message)}
                </p>
            ) : null}

            <div className="grid items-end gap-3 sm:grid-cols-[1fr_auto_auto]">
                <FormField
                    control={form.control}
                    name={`rows.${index}.description`}
                    render={({ field }) => (
                        <FormItem className="min-w-0">
                            <FormLabel>
                                {t('page.project_timesheets.grid.note')}
                            </FormLabel>
                            <FormControl>
                                <Input {...field} />
                            </FormControl>
                        </FormItem>
                    )}
                />
                <FormField
                    control={form.control}
                    name={`rows.${index}.is_billable`}
                    render={({ field }) => (
                        <FormItem className="flex items-center gap-2 pb-1.5">
                            <FormControl>
                                <Switch
                                    checked={field.value}
                                    onCheckedChange={field.onChange}
                                    aria-label={t(
                                        'page.project_timesheets.grid.billable',
                                    )}
                                />
                            </FormControl>
                            <FormLabel className="text-sm font-normal">
                                {t('page.project_timesheets.grid.billable')}
                            </FormLabel>
                        </FormItem>
                    )}
                />
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={!canRemove}
                    onClick={onRemove}
                    aria-label={t('page.project_timesheets.grid.remove_row')}
                    className="text-destructive-foreground max-md:h-11"
                >
                    <Trash2 className="size-4" />
                </Button>
            </div>
        </div>
    );
}

/** Per hari: total jam timesheet dibandingkan jam absensi HRM (baca saja). */
function AttendanceStrip({
    totals,
    dates,
    attendance,
    isLoading,
}: Readonly<{
    totals: number[];
    dates: string[];
    attendance: Record<string, number> | null | undefined;
    isLoading: boolean;
}>) {
    const { t } = useTranslation();
    const unavailable = attendance === null || attendance === undefined;

    return (
        <div
            className="grid gap-2 rounded-lg bg-muted/40 p-3"
            data-testid="timesheet-attendance-strip"
        >
            <div className="grid grid-cols-4 gap-2 sm:grid-cols-7">
                {DAY_KEYS.map((key, day) => {
                    const total = totals[day] ?? 0;
                    const hours = attendance?.[dates[day] ?? ''];
                    const exceeds =
                        total > 0 &&
                        !unavailable &&
                        (hours === undefined || total > hours + EPSILON);

                    return (
                        <div
                            key={key}
                            className="min-w-0 text-right text-xs tabular-nums"
                            data-testid={`timesheet-day-${key}`}
                            data-exceeds={exceeds ? 'true' : 'false'}
                        >
                            <div className="text-muted-foreground">
                                {t(`page.project_timesheets.day.${key}`)}
                            </div>
                            <div className="text-sm font-medium">
                                {formatHours(total)}
                            </div>
                            <div
                                className={cn(
                                    'text-muted-foreground',
                                    exceeds && 'text-warning',
                                )}
                            >
                                {(() => {
                                    if (isLoading) return '…';
                                    if (unavailable) return '–';

                                    return hours === undefined
                                        ? t(
                                              'page.project_timesheets.attendance.none',
                                          )
                                        : `${formatHours(hours)} ${t('page.project_timesheets.unit.hours')}`;
                                })()}
                            </div>
                        </div>
                    );
                })}
            </div>
            <p className="text-xs text-muted-foreground">
                <LabelText
                    label={{
                        key: 'page.project_timesheets.attendance.legend',
                        fallback:
                            'Top: timesheet hours. Bottom: HRM attendance hours.',
                    }}
                />
            </p>
        </div>
    );
}

export function TimesheetGridEditor({
    form,
    scope,
    open,
}: Readonly<{ form: Form; scope: TimesheetScope; open: boolean }>) {
    const { t } = useTranslation();
    const { fields, append, remove } = useFieldArray({
        control: form.control,
        name: 'rows',
    });
    const rows = useWatch({ control: form.control, name: 'rows' });
    const weekStart = useWatch({
        control: form.control,
        name: 'week_start_date',
    });
    const employeeId = useWatch({ control: form.control, name: 'employee_id' });

    const dates = weekDates(weekStart ?? '');
    const totals = dailyTotals(rows ?? []);
    const attendance = useWeekAttendanceHours(
        scope,
        employeeId ?? '',
        weekStart ?? '',
        open,
    );
    const weekTotal = totals.reduce((sum, value) => sum + value, 0);

    return (
        <div className="grid gap-3" data-testid="timesheet-grid">
            {fields.map((field, index) => (
                <GridRow
                    key={field.id}
                    form={form}
                    index={index}
                    scope={scope}
                    dates={dates}
                    canRemove={fields.length > 1}
                    onRemove={() => remove(index)}
                />
            ))}
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => append(emptyRow())}
                    className="max-md:h-11"
                >
                    <Plus className="mr-1 size-4" />
                    {t('page.project_timesheets.grid.add_row')}
                </Button>
                <span
                    className="text-sm font-medium tabular-nums"
                    data-testid="timesheet-week-total"
                >
                    {t('page.project_timesheets.grid.week_total')}:{' '}
                    {formatHours(weekTotal)}{' '}
                    {t('page.project_timesheets.unit.hours')}
                </span>
            </div>
            <AttendanceStrip
                totals={totals}
                dates={dates}
                attendance={attendance.data}
                isLoading={attendance.isLoading}
            />
        </div>
    );
}
