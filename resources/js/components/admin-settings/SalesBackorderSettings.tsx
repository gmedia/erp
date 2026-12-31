import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { useState } from 'react';

export interface SalesBackorderSettingsData {
    sales_backorder_enabled?: boolean | null;
}

export function SalesBackorderSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: SalesBackorderSettingsData | undefined;
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [enabled, setEnabled] = useState(
        Boolean(settings?.sales_backorder_enabled),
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
                sales_backorder_enabled: enabled,
            });
            await onSaved?.();
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            const fieldErrors = mapFirstValidationErrors(error);
            setErrors(fieldErrors);

            if (Object.keys(fieldErrors).length === 0) {
                handleApiError(error, t('sales_backorder.ui.save_failed'));
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <SettingsSection
            title={t('sales_backorder.ui.title')}
            description={t('sales_backorder.ui.description')}
            actions={
                <SettingsSaveButton
                    formId="sales-backorder-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-sales-backorder-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="sales-backorder-settings-form"
                onSubmit={handleSubmit}
                data-testid="sales-backorder-settings-form"
            >
                <SettingsRow
                    label={t('sales_backorder.ui.enabled')}
                    htmlFor="sales_backorder_enabled"
                    description={t('sales_backorder.ui.enabled_hint')}
                    error={errors.sales_backorder_enabled}
                >
                    <Switch
                        id="sales_backorder_enabled"
                        checked={enabled}
                        onCheckedChange={setEnabled}
                        disabled={!canEdit}
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}
