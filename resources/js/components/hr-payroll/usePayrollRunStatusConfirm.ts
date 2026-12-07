'use client';

import { useState } from 'react';

import {
    type PayrollRunAction,
    usePayrollRunActions,
} from '@/components/hr-payroll/usePayrollRunActions';
import { type PayrollRun } from '@/types/hr-payroll';

/**
 * Konfirmasi aksi workflow untuk detail run. Saat aksi sukses, `onSuccess` dipanggil
 * (detail menutup/menyegarkan) dan dialog konfirmasi ditutup.
 */
export function usePayrollRunStatusConfirm(
    item: PayrollRun,
    onSuccess?: (action: PayrollRunAction) => void,
) {
    const { run, processing, processingLabel, configFor } =
        usePayrollRunActions();
    const [pending, setPending] = useState<PayrollRunAction | null>(null);

    const actions = configFor(item);
    const config = actions.find(({ action }) => action === pending);

    const confirm = async () => {
        if (pending && (await run(item, pending))) {
            const done = pending;
            setPending(null);
            onSuccess?.(done);
        }
    };

    return {
        actions,
        config,
        processing,
        processingLabel: pending ? processingLabel(pending) : '',
        select: setPending,
        cancelPending: () => setPending(null),
        confirm,
    };
}
