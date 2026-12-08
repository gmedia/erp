'use client';

import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import type {
    BomConfirmAction,
    BomVersionActions,
} from './useBomVersionActions';

function buildConfig(
    action: BomConfirmAction,
    version: number,
    t: (key: string, params?: Record<string, string>) => string,
): StatusActionConfig<BomConfirmAction> {
    const params = { version: String(version) };

    return {
        action,
        label: t(`page.boms.action.${action}`),
        title: t(`page.boms.confirm.${action}_title`, params),
        description: t(`page.boms.confirm.${action}_description`, params),
        confirmLabel: t(`page.boms.action.${action}`),
    };
}

/** Konfirmasi aktivasi/pengarsipan versi BOM. */
export function BomVersionConfirmDialog({
    actions,
    onConfirmed,
}: Readonly<{
    actions: BomVersionActions;
    onConfirmed?: () => void;
}>) {
    const { t } = useTranslation();
    const target = actions.target;

    return (
        <StatusActionDialog
            config={
                target
                    ? buildConfig(
                          target.action,
                          target.version.version_number,
                          t,
                      )
                    : undefined
            }
            processing={actions.busy}
            processingLabel={t('common.saving')}
            onConfirm={() => {
                void actions.confirm().then((ok) => {
                    if (ok) {
                        onConfirmed?.();
                    }
                });
            }}
            onCancel={actions.clear}
        />
    );
}
