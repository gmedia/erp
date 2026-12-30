import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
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
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { useState } from 'react';

export interface PaymentReminderSettingsData {
    payment_reminder_enabled?: boolean | null;
    payment_reminder_days?: string | null;
    payment_reminder_locale?: string | null;
}

const DEFAULT_DAYS = '3,14,30';

export function PaymentReminderSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: PaymentReminderSettingsData | undefined;
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [enabled, setEnabled] = useState(
        Boolean(settings?.payment_reminder_enabled),
    );
    const [days, setDays] = useState(
        settings?.payment_reminder_days || DEFAULT_DAYS,
    );
    const [locale, setLocale] = useState(
        settings?.payment_reminder_locale || 'id',
    );
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        try {
            await axiosInstance.put('/api/admin-settings', {
                payment_reminder_enabled: enabled,
                payment_reminder_days: days,
                payment_reminder_locale: locale,
            });
            await onSaved?.();
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            const fieldErrors = mapFirstValidationErrors(error);
            setErrors(fieldErrors);

            if (Object.keys(fieldErrors).length === 0) {
                handleApiError(error, t('payment_reminder.ui.save_failed'));
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <SettingsSection
            title={t('payment_reminder.ui.title')}
            description={t('payment_reminder.ui.description')}
            actions={
                <SettingsSaveButton
                    formId="payment-reminder-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-payment-reminder-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="payment-reminder-settings-form"
                onSubmit={handleSubmit}
                data-testid="payment-reminder-settings-form"
            >
                <SettingsRow
                    label={t('payment_reminder.ui.enabled')}
                    htmlFor="payment_reminder_enabled"
                    description={t('payment_reminder.ui.enabled_hint')}
                    error={errors.payment_reminder_enabled}
                >
                    <Switch
                        id="payment_reminder_enabled"
                        checked={enabled}
                        onCheckedChange={setEnabled}
                        disabled={!canEdit}
                    />
                </SettingsRow>
                <SettingsRow
                    label={t('payment_reminder.ui.days')}
                    htmlFor="payment_reminder_days"
                    description={t('payment_reminder.ui.days_hint')}
                    error={errors.payment_reminder_days}
                >
                    <Input
                        id="payment_reminder_days"
                        value={days}
                        onChange={(event) => setDays(event.target.value)}
                        placeholder={DEFAULT_DAYS}
                        maxLength={40}
                        disabled={!canEdit}
                    />
                </SettingsRow>
                <SettingsRow
                    label={t('payment_reminder.ui.locale')}
                    htmlFor="payment_reminder_locale"
                    description={t('payment_reminder.ui.locale_hint')}
                    error={errors.payment_reminder_locale}
                >
                    <Select
                        value={locale}
                        onValueChange={setLocale}
                        disabled={!canEdit}
                    >
                        <SelectTrigger
                            id="payment_reminder_locale"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="id">Bahasa Indonesia</SelectItem>
                            <SelectItem value="en">English</SelectItem>
                        </SelectContent>
                    </Select>
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}
