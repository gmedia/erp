'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { AlertTriangle } from 'lucide-react';
import { Link } from 'react-router-dom';
import { useLowStockAlerts } from './LowStockTab';

export function LowStockBanner() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canView = can('warehouse_reorder_point');
    const { data: alerts = [] } = useLowStockAlerts(canView);

    if (!canView || alerts.length === 0) {
        return null;
    }

    return (
        <Alert className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex items-start gap-2">
                <AlertTriangle
                    className="mt-0.5 h-4 w-4 shrink-0"
                    aria-hidden
                />
                <AlertDescription>
                    {t('page.reorder_points.low_stock_banner', {
                        count: String(alerts.length),
                    })}
                </AlertDescription>
            </div>
            <Button asChild variant="outline" size="sm">
                <Link to="/reorder-points?tab=low-stock">
                    <LabelText
                        label={{
                            key: 'page.reorder_points.low_stock_banner_action',
                            fallback: 'View low-stock items',
                        }}
                    />
                </Link>
            </Button>
        </Alert>
    );
}
