import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { PresetTypeBadge } from '@/components/permissions/PresetTypeBadge';
import { useTranslation } from '@/contexts/i18n-context';
import { usePresetText } from '@/hooks/permissions/usePermissionPresets';
import { PermissionPreset } from '@/types/permission-preset';
import { memo } from 'react';

interface PresetViewDialogProps {
    preset: PermissionPreset | null;
    onClose: () => void;
}

export const PresetViewDialog = memo(function PresetViewDialog({
    preset,
    onClose,
}: Readonly<PresetViewDialogProps>) {
    const { t } = useTranslation();
    const presetText = usePresetText();

    if (!preset) {
        return null;
    }

    const { name, description } = presetText(preset);

    return (
        <ViewModalShell
            open
            onClose={onClose}
            title={name}
            description={t('common.view_details')}
        >
            <div className="space-y-4">
                <div className="grid gap-3 sm:grid-cols-2">
                    <ViewField
                        label={t('permission_presets.ui.view_code')}
                        value={preset.code}
                        className="break-all"
                    />
                    <ViewField
                        label={t('permission_presets.ui.column_type')}
                        value={<PresetTypeBadge isSystem={preset.is_system} />}
                    />
                    <div className="sm:col-span-2">
                        <ViewField
                            label={t('permission_presets.ui.view_description')}
                            value={description}
                        />
                    </div>
                </div>
                <div className="space-y-1">
                    <h4 className="text-xs text-muted-foreground">
                        {t('permission_presets.ui.view_permissions', {
                            count: String(preset.permission_count),
                        })}
                    </h4>
                    <ul className="grid gap-x-4 text-sm sm:grid-cols-2">
                        {preset.permissions.map((permission) => (
                            <li
                                key={permission.id}
                                className="border-b border-border py-1.5"
                            >
                                {permission.display_name}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </ViewModalShell>
    );
});
