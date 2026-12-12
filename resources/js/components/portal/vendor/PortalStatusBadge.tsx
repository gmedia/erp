import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { portalStatusLabel } from '@/lib/portal-vendor';
import { statusBadgeVariant } from '@/lib/status-badge';

export function PortalStatusBadge({ status }: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={statusBadgeVariant(status)}>
            {portalStatusLabel(status, t)}
        </Badge>
    );
}
