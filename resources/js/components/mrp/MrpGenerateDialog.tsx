'use client';

import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { MrpRunItem } from '@/types/manufacturing-mrp';
import { parseApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { toast } from 'sonner';
import { MRP_RUNS_QUERY_KEY, mrpRunPath } from './mrp-helpers';

interface MrpGenerateDialogProps {
    run: MrpRunItem | null;
    open: boolean;
    /** Jumlah baris kekurangan yang akan dibuatkan draf (beli + produksi). */
    pendingCount: number;
    onOpenChange: (open: boolean) => void;
}

/** Konfirmasi satu klik: hasilkan draf PR dan draf Perintah Produksi dari baris kekurangan run. */
export function MrpGenerateDialog({
    run,
    open,
    pendingCount,
    onOpenChange,
}: Readonly<MrpGenerateDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [busy, setBusy] = useState(false);

    const config: StatusActionConfig<'generate'> | undefined =
        open && run
            ? {
                  action: 'generate',
                  label: t('page.mrp.action.generate'),
                  title: t('page.mrp.generate.title', {
                      number: run.run_number,
                  }),
                  description: t('page.mrp.generate.description', {
                      count: String(pendingCount),
                  }),
                  confirmLabel: t('page.mrp.action.generate'),
              }
            : undefined;

    const confirm = async () => {
        if (!run) return;
        setBusy(true);
        try {
            await axiosInstance.post(mrpRunPath(run, 'generate'), {});
            await queryClient.invalidateQueries({
                queryKey: MRP_RUNS_QUERY_KEY,
            });
            toast.success(t('page.mrp.toast.generate_success'));
            onOpenChange(false);
        } catch (error: unknown) {
            toast.error(parseApiError(error).message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <StatusActionDialog
            config={config}
            processing={busy}
            processingLabel={t('common.saving')}
            onConfirm={() => {
                void confirm();
            }}
            onCancel={() => onOpenChange(false)}
        />
    );
}
