import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';

export function PresetTypeBadge({ isSystem }: Readonly<{ isSystem: boolean }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={isSystem ? 'neutral' : 'info'}>
            {isSystem
                ? t('permission_presets.ui.type_system')
                : t('permission_presets.ui.type_custom')}
        </Badge>
    );
}
