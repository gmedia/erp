'use client';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import type { useSubscriptionLifecycle } from './useSubscriptionLifecycle';

/** Dialog konfirmasi aksi siklus hidup langganan (shadcn AlertDialog). */
export function SubscriptionLifecycleDialog({
    lifecycle,
}: Readonly<{ lifecycle: ReturnType<typeof useSubscriptionLifecycle> }>) {
    const { t } = useTranslation();

    return (
        <StatusActionDialog
            config={lifecycle.config}
            processing={lifecycle.processing}
            processingLabel={t('common.saving')}
            onConfirm={() => void lifecycle.confirm()}
            onCancel={lifecycle.clear}
        />
    );
}
