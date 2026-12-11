'use client';

import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { portalStatusKey, portalStatusVariant } from '@/lib/portal/format';

/** Badge status portal dengan warna semantik dan label `portal_ui.status_*`. */
export function PortalStatusBadge({ status }: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={portalStatusVariant(status)}>
            {t(portalStatusKey(status))}
        </Badge>
    );
}
