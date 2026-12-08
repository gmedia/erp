'use client';

import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import type { ProductionOrderConfirmAction } from './production-order-helpers';
import type { ProductionOrderActions } from './useProductionOrderActions';

function buildConfig(
    action: ProductionOrderConfirmAction,
    orderNumber: string,
    t: (key: string, params?: Record<string, string>) => string,
): StatusActionConfig<ProductionOrderConfirmAction> {
    const params = { number: orderNumber };

    return {
        action,
        label: t(`page.production_orders.action.${action}`),
        title: t(`page.production_orders.confirm.${action}_title`, params),
        description: t(
            `page.production_orders.confirm.${action}_description`,
            params,
        ),
        confirmLabel: t(`page.production_orders.action.${action}`),
    };
}

/** Konfirmasi ajukan/rilis/batalkan perintah produksi. */
export function ProductionOrderConfirmDialog({
    actions,
}: Readonly<{ actions: ProductionOrderActions }>) {
    const { t } = useTranslation();
    const target = actions.target;

    return (
        <StatusActionDialog
            config={
                target
                    ? buildConfig(target.action, target.order.order_number, t)
                    : undefined
            }
            processing={actions.busy}
            processingLabel={t('common.saving')}
            onConfirm={() => {
                void actions.confirm();
            }}
            onCancel={actions.clear}
        />
    );
}
