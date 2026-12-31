import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { useState } from 'react';

export interface PersonalDataSettingsData {
    personal_data_deadline_hours?: number | null;
}

const DEFAULT_DEADLINE_HOURS = 72;
const MAX_DEADLINE_HOURS = 720;

export function PersonalDataSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: PersonalDataSettingsData | undefined;
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [hours, setHours] = useState(
        String(
            settings?.personal_data_deadline_hours || DEFAULT_DEADLINE_HOURS,
        ),
    );
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [error, setError] = useState<string>();

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setError(undefined);
        setRecentlySuccessful(false);

        try {
            await axiosInstance.put('/api/admin-settings', {
                personal_data_deadline_hours: hours,
            });
            await onSaved?.();
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (caught: unknown) {
            const fieldError =
                mapFirstValidationErrors(caught).personal_data_deadline_hours;
            setError(fieldError);

            if (!fieldError) {
                handleApiError(caught, t('personal_data.settings.save_failed'));
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <SettingsSection
            title={t('personal_data.settings.title')}
            description={t('personal_data.settings.description')}
            actions={
                <SettingsSaveButton
                    formId="personal-data-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-personal-data-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="personal-data-settings-form"
                onSubmit={handleSubmit}
                data-testid="personal-data-settings-form"
            >
                <SettingsRow
                    label={t('personal_data.settings.deadline_hours')}
                    htmlFor="personal_data_deadline_hours"
                    description={t(
                        'personal_data.settings.deadline_hours_hint',
                    )}
                    error={error}
                >
                    <Input
                        id="personal_data_deadline_hours"
                        type="number"
                        min={1}
                        max={MAX_DEADLINE_HOURS}
                        value={hours}
                        onChange={(event) => setHours(event.target.value)}
                        disabled={!canEdit}
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}
