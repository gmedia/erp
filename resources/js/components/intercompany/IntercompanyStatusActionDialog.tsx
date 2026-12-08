'use client';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import type { IntercompanyWorkflow } from './useIntercompanyWorkflow';

/** Konfirmasi aksi workflow (submit/approve/post/cancel) yang dibagi seluruh baris tabel. */
export function IntercompanyStatusActionDialog({
    workflow,
}: Readonly<{ workflow: IntercompanyWorkflow }>) {
    const { t } = useTranslation();
    const action = workflow.target?.action;

    return (
        <StatusActionDialog
            config={
                action
                    ? {
                          action,
                          label: t(`page.intercompany.action.${action}`),
                          title: t(`page.intercompany.confirm.${action}_title`),
                          description: t(
                              `page.intercompany.confirm.${action}_description`,
                          ),
                          confirmLabel: t(`page.intercompany.action.${action}`),
                      }
                    : undefined
            }
            processing={workflow.busy}
            processingLabel={t('common.saving')}
            onConfirm={() => {
                void workflow.confirm();
            }}
            onCancel={workflow.clear}
        />
    );
}
