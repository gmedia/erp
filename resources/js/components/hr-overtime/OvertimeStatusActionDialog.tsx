'use client';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { buildOvertimeStatusConfig } from './overtime-status-config';
import type { useOvertimeWorkflow } from './useOvertimeWorkflow';

type OvertimeWorkflow = ReturnType<typeof useOvertimeWorkflow>;

/**
 * Konfirmasi aksi workflow lembur (submit/approve/cancel). Dipakai bersama oleh
 * baris tabel dan dialog detail agar teks dan perilaku konfirmasi tidak diduplikasi.
 */
export function OvertimeStatusActionDialog({
    workflow,
    onConfirmed,
}: Readonly<{
    workflow: OvertimeWorkflow;
    /** Dipanggil setelah aksi berhasil (mis. menutup modal detail agar tidak basi). */
    onConfirmed?: () => void;
}>) {
    const { t } = useTranslation();
    const target = workflow.target;
    const config =
        target && target.action !== 'reject'
            ? buildOvertimeStatusConfig(target.action, t)
            : undefined;

    return (
        <StatusActionDialog
            config={config}
            processing={workflow.busy}
            processingLabel={t('common.saving')}
            onConfirm={() => {
                void workflow.confirm().then((ok) => {
                    if (ok) {
                        onConfirmed?.();
                    }
                });
            }}
            onCancel={workflow.clear}
        />
    );
}
