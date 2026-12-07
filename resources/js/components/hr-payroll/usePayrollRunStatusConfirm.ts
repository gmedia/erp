'use client';

import { useState } from 'react';

import {
    PAYROLL_INPUT_ACTIONS,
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
    const isInput = pending !== null && PAYROLL_INPUT_ACTIONS.includes(pending);
    // Aksi berinput (bayar, balik) memakai dialog form; sisanya konfirmasi ya/tidak.
    const config = isInput
        ? undefined
        : actions.find(({ action }) => action === pending);
    const inputConfig = isInput
        ? actions.find(({ action }) => action === pending)
        : undefined;

    const execute = async (body?: object): Promise<boolean> => {
        if (!pending) {
            return false;
        }

        const succeeded = await run(item, pending, body);

        if (succeeded) {
            const done = pending;
            setPending(null);
            onSuccess?.(done);
        }

        return succeeded;
    };

    return {
        actions,
        config,
        inputAction: isInput ? pending : null,
        inputConfig,
        processing,
        processingLabel: pending ? processingLabel(pending) : '',
        select: setPending,
        cancelPending: () => setPending(null),
        confirm: async () => {
            await execute();
        },
        submitInput: execute,
    };
}
