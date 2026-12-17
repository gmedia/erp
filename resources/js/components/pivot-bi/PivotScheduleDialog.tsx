'use client';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { useEffect, useMemo, useState } from 'react';
import {
    DATE_WINDOW_OPTIONS,
    DELIVERY_CHANNEL_OPTIONS,
    EXPORT_FORMAT_OPTIONS,
    formatHourWib,
    FREQUENCY_OPTIONS,
    HOUR_OPTIONS,
    MAX_RECIPIENTS,
    WEEKDAY_OPTIONS,
    type PivotBranchOption,
    type PivotDateWindow,
    type PivotDefinitionOption,
    type PivotDeliveryChannel,
    type PivotExportFormat,
    type PivotFrequency,
    type PivotSchedule,
    type PivotSchedulePayload,
    type PivotUserOption,
} from './types';

type PivotScheduleDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    schedule: PivotSchedule | null;
    definitions: PivotDefinitionOption[];
    users: PivotUserOption[];
    branches: PivotBranchOption[];
    currentUserId: number | null;
    saving: boolean;
    onSubmit: (payload: PivotSchedulePayload) => Promise<void>;
};

export function PivotScheduleDialog({
    open,
    onOpenChange,
    schedule,
    definitions,
    users,
    branches,
    currentUserId,
    saving,
    onSubmit,
}: Readonly<PivotScheduleDialogProps>) {
    const { t } = useTranslation();

    const [name, setName] = useState('');
    const [definitionId, setDefinitionId] = useState('');
    const [frequency, setFrequency] = useState<PivotFrequency>('daily');
    const [dayOfWeek, setDayOfWeek] = useState('1');
    const [dayOfMonth, setDayOfMonth] = useState('1');
    const [hour, setHour] = useState('7');
    const [dateWindow, setDateWindow] = useState<PivotDateWindow>('yesterday');
    const [exportFormat, setExportFormat] = useState<PivotExportFormat>('csv');
    const [branchId, setBranchId] = useState('all');
    const [channels, setChannels] = useState<PivotDeliveryChannel[]>([
        'in_app',
    ]);
    const [recipientIds, setRecipientIds] = useState<number[]>([]);
    const [isActive, setIsActive] = useState(true);
    const [error, setError] = useState<string | null>(null);

    const definitionOptions = useMemo(
        () =>
            definitions.filter(
                (definition) =>
                    definition.is_shared ||
                    definition.id === schedule?.pivot_report_definition_id,
            ),
        [definitions, schedule],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        setError(null);

        if (schedule) {
            setName(schedule.name);
            setDefinitionId(String(schedule.pivot_report_definition_id));
            setFrequency(schedule.frequency);
            setDayOfWeek(String(schedule.day_of_week ?? 1));
            setDayOfMonth(String(schedule.day_of_month ?? 1));
            setHour(String(schedule.run_hour_wib));
            setDateWindow(schedule.date_window);
            setExportFormat(schedule.export_format);
            setBranchId(
                schedule.branch_id === null
                    ? 'all'
                    : String(schedule.branch_id),
            );
            setChannels(
                schedule.delivery_channels.length > 0
                    ? schedule.delivery_channels
                    : ['in_app'],
            );
            setRecipientIds(schedule.recipient_user_ids);
            setIsActive(schedule.is_active);

            return;
        }

        const shared =
            definitions.find((definition) => definition.is_shared) ??
            definitions[0];

        setName('');
        setDefinitionId(shared ? String(shared.id) : '');
        setFrequency('daily');
        setDayOfWeek('1');
        setDayOfMonth('1');
        setHour('7');
        setDateWindow('yesterday');
        setExportFormat('csv');
        setBranchId('all');
        setChannels(['in_app']);
        setRecipientIds(currentUserId !== null ? [currentUserId] : []);
        setIsActive(true);
    }, [currentUserId, definitions, open, schedule]);

    const toggleChannel = (
        channel: PivotDeliveryChannel,
        checked: boolean,
    ): void => {
        setChannels((current) => {
            if (checked) {
                return current.includes(channel)
                    ? current
                    : [...current, channel];
            }

            return current.filter((item) => item !== channel);
        });
    };

    const toggleRecipient = (id: number, checked: boolean): void => {
        setRecipientIds((current) => {
            if (checked) {
                return current.includes(id) ? current : [...current, id];
            }

            return current.filter((item) => item !== id);
        });
    };

    const handleSubmit = async (): Promise<void> => {
        const trimmed = name.trim();

        if (trimmed === '') {
            setError(t('pivot_bi.schedule_error_name'));

            return;
        }

        const parsedDefinitionId = Number(definitionId);

        if (!Number.isFinite(parsedDefinitionId) || parsedDefinitionId <= 0) {
            setError(t('pivot_bi.schedule_error_definition'));

            return;
        }

        if (channels.length === 0) {
            setError(t('pivot_bi.schedule_error_channels'));

            return;
        }

        if (recipientIds.length === 0) {
            setError(t('pivot_bi.schedule_error_recipients'));

            return;
        }

        if (recipientIds.length > MAX_RECIPIENTS) {
            setError(t('pivot_bi.schedule_error_recipients_max'));

            return;
        }

        setError(null);
        await onSubmit({
            name: trimmed,
            pivot_report_definition_id: parsedDefinitionId,
            branch_id: branchId === 'all' ? null : Number(branchId),
            frequency,
            run_hour_wib: Number(hour),
            day_of_week: frequency === 'weekly' ? Number(dayOfWeek) : null,
            day_of_month: frequency === 'monthly' ? Number(dayOfMonth) : null,
            date_window: dateWindow,
            export_format: exportFormat,
            delivery_channels: channels,
            recipient_user_ids: recipientIds,
            is_active: isActive,
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className="max-h-[90dvh] overflow-x-hidden overflow-y-auto sm:max-w-2xl"
            >
                <DialogHeader>
                    <DialogTitle>
                        {schedule
                            ? t('pivot_bi.schedule_dialog_edit_title')
                            : t('pivot_bi.schedule_dialog_create_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('pivot_bi.schedule_dialog_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid min-w-0 gap-4 sm:grid-cols-2">
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="pivot-schedule-name">
                            {t('pivot_bi.schedule_name')}
                        </Label>
                        <Input
                            id="pivot-schedule-name"
                            data-testid="pivot-schedule-name"
                            value={name}
                            maxLength={160}
                            placeholder={t(
                                'pivot_bi.schedule_name_placeholder',
                            )}
                            onChange={(event) => setName(event.target.value)}
                        />
                    </div>

                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="pivot-schedule-definition">
                            {t('pivot_bi.schedule_definition')}
                        </Label>
                        <Select
                            value={definitionId}
                            onValueChange={setDefinitionId}
                        >
                            <SelectTrigger
                                id="pivot-schedule-definition"
                                aria-label={t('pivot_bi.schedule_definition')}
                            >
                                <SelectValue
                                    placeholder={t(
                                        'pivot_bi.schedule_definition_placeholder',
                                    )}
                                />
                            </SelectTrigger>
                            <SelectContent>
                                {definitionOptions.map((definition) => (
                                    <SelectItem
                                        key={definition.ulid}
                                        value={String(definition.id)}
                                    >
                                        {definition.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="pivot-schedule-frequency">
                            {t('pivot_bi.schedule_frequency')}
                        </Label>
                        <Select
                            value={frequency}
                            onValueChange={(value) =>
                                setFrequency(value as PivotFrequency)
                            }
                        >
                            <SelectTrigger
                                id="pivot-schedule-frequency"
                                aria-label={t('pivot_bi.schedule_frequency')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {FREQUENCY_OPTIONS.map((option) => (
                                    <SelectItem key={option} value={option}>
                                        {t(`pivot_bi.frequency_${option}`)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    {frequency === 'weekly' ? (
                        <div className="grid gap-2">
                            <Label htmlFor="pivot-schedule-weekday">
                                {t('pivot_bi.schedule_day_of_week')}
                            </Label>
                            <Select
                                value={dayOfWeek}
                                onValueChange={setDayOfWeek}
                            >
                                <SelectTrigger
                                    id="pivot-schedule-weekday"
                                    aria-label={t(
                                        'pivot_bi.schedule_day_of_week',
                                    )}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {WEEKDAY_OPTIONS.map((day) => (
                                        <SelectItem
                                            key={day}
                                            value={String(day)}
                                        >
                                            {t(`pivot_bi.weekday_${day}`)}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    ) : null}

                    {frequency === 'monthly' ? (
                        <div className="grid gap-2">
                            <Label htmlFor="pivot-schedule-day-of-month">
                                {t('pivot_bi.schedule_day_of_month')}
                            </Label>
                            <Select
                                value={dayOfMonth}
                                onValueChange={setDayOfMonth}
                            >
                                <SelectTrigger
                                    id="pivot-schedule-day-of-month"
                                    aria-label={t(
                                        'pivot_bi.schedule_day_of_month',
                                    )}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Array.from(
                                        { length: 28 },
                                        (_, index) => index + 1,
                                    ).map((day) => (
                                        <SelectItem
                                            key={day}
                                            value={String(day)}
                                        >
                                            {t(
                                                'pivot_bi.schedule_day_of_month_value',
                                                { day: String(day) },
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    ) : null}

                    <div className="grid gap-2">
                        <Label htmlFor="pivot-schedule-hour">
                            {t('pivot_bi.schedule_hour_wib')}
                        </Label>
                        <Select value={hour} onValueChange={setHour}>
                            <SelectTrigger
                                id="pivot-schedule-hour"
                                aria-label={t('pivot_bi.schedule_hour_wib')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {HOUR_OPTIONS.map((option) => (
                                    <SelectItem
                                        key={option}
                                        value={String(option)}
                                    >
                                        {formatHourWib(option)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="pivot-schedule-date-window">
                            {t('pivot_bi.schedule_date_window')}
                        </Label>
                        <Select
                            value={dateWindow}
                            onValueChange={(value) =>
                                setDateWindow(value as PivotDateWindow)
                            }
                        >
                            <SelectTrigger
                                id="pivot-schedule-date-window"
                                aria-label={t('pivot_bi.schedule_date_window')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {DATE_WINDOW_OPTIONS.map((option) => (
                                    <SelectItem key={option} value={option}>
                                        {t(`pivot_bi.window_${option}`)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="pivot-schedule-export-format">
                            {t('pivot_bi.schedule_export_format')}
                        </Label>
                        <Select
                            value={exportFormat}
                            onValueChange={(value) =>
                                setExportFormat(value as PivotExportFormat)
                            }
                        >
                            <SelectTrigger
                                id="pivot-schedule-export-format"
                                aria-label={t(
                                    'pivot_bi.schedule_export_format',
                                )}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {EXPORT_FORMAT_OPTIONS.map((option) => (
                                    <SelectItem key={option} value={option}>
                                        {option.toUpperCase()}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="pivot-schedule-branch">
                            {t('pivot_bi.schedule_branch')}
                        </Label>
                        <Select value={branchId} onValueChange={setBranchId}>
                            <SelectTrigger
                                id="pivot-schedule-branch"
                                aria-label={t('pivot_bi.schedule_branch')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    {t('pivot_bi.schedule_branch_all')}
                                </SelectItem>
                                {branches.map((branch) => (
                                    <SelectItem
                                        key={branch.id}
                                        value={String(branch.id)}
                                    >
                                        {branch.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2 sm:col-span-2">
                        <Label>{t('pivot_bi.schedule_channels')}</Label>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            {DELIVERY_CHANNEL_OPTIONS.map((channel) => (
                                <div
                                    key={channel}
                                    className="flex items-center gap-2"
                                >
                                    <Checkbox
                                        id={`pivot-schedule-channel-${channel}`}
                                        aria-label={
                                            channel === 'in_app'
                                                ? t(
                                                      'pivot_bi.schedule_channel_in_app',
                                                  )
                                                : t(
                                                      'pivot_bi.schedule_channel_email',
                                                  )
                                        }
                                        checked={channels.includes(channel)}
                                        onCheckedChange={(checked) =>
                                            toggleChannel(
                                                channel,
                                                checked === true,
                                            )
                                        }
                                    />
                                    <Label
                                        htmlFor={`pivot-schedule-channel-${channel}`}
                                    >
                                        {channel === 'in_app'
                                            ? t(
                                                  'pivot_bi.schedule_channel_in_app',
                                              )
                                            : t(
                                                  'pivot_bi.schedule_channel_email',
                                              )}
                                    </Label>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="grid gap-2 sm:col-span-2">
                        <Label>{t('pivot_bi.schedule_recipients')}</Label>
                        <p className="text-xs text-muted-foreground">
                            {t('pivot_bi.schedule_recipients_hint')}
                        </p>
                        <div
                            data-testid="pivot-schedule-recipients"
                            className="grid max-h-40 gap-2 overflow-y-auto rounded-lg bg-secondary p-2"
                        >
                            {users.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    {t('pivot_bi.schedule_no_recipients')}
                                </p>
                            ) : (
                                users.map((recipient) => (
                                    <div
                                        key={recipient.id}
                                        className="flex items-center gap-2"
                                    >
                                        <Checkbox
                                            id={`pivot-schedule-recipient-${recipient.id}`}
                                            aria-label={recipient.name}
                                            checked={recipientIds.includes(
                                                recipient.id,
                                            )}
                                            onCheckedChange={(checked) =>
                                                toggleRecipient(
                                                    recipient.id,
                                                    checked === true,
                                                )
                                            }
                                        />
                                        <Label
                                            htmlFor={`pivot-schedule-recipient-${recipient.id}`}
                                            className="min-w-0 break-words"
                                        >
                                            {recipient.name}
                                        </Label>
                                    </div>
                                ))
                            )}
                        </div>
                    </div>

                    <div className="flex items-center gap-2 sm:col-span-2">
                        <Switch
                            id="pivot-schedule-active"
                            checked={isActive}
                            onCheckedChange={setIsActive}
                        />
                        <Label htmlFor="pivot-schedule-active">
                            {t('pivot_bi.schedule_active_label')}
                        </Label>
                    </div>
                </div>

                {error ? (
                    <p
                        role="alert"
                        className="text-sm text-destructive-foreground"
                    >
                        {error}
                    </p>
                ) : null}

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={saving}
                        onClick={() => onOpenChange(false)}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        data-testid="pivot-schedule-save"
                        disabled={saving}
                        onClick={() => {
                            void handleSubmit();
                        }}
                    >
                        {saving
                            ? t('common.saving')
                            : t('pivot_bi.schedule_save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
