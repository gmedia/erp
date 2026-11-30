import { useTranslation } from '@/contexts/i18n-context';
import { entityTypeTranslationKey, formatClassName } from '@/lib/status-badge';

export function EntityTypeLabel({
    entityType,
}: Readonly<{ entityType: string | null | undefined }>) {
    const { t } = useTranslation();
    const fallback = formatClassName(entityType);
    const key = entityTypeTranslationKey(entityType);

    if (!key) {
        return <>{fallback}</>;
    }

    const translated = t(key);

    return <>{translated === key ? fallback : translated}</>;
}
