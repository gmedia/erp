'use client';

import { useState } from 'react';
import type { FinanceDirection } from './useEligibleDocuments';

/**
 * State arah (piutang/utang) dan pihak lawan (pelanggan/pemasok) untuk formulir
 * Kontrabon dan Giro Mundur. Mengganti arah mengosongkan pelanggan dan pemasok.
 */
export function useFinanceParty() {
    const [direction, setDirection] = useState<FinanceDirection>('receivable');
    const [customerId, setCustomerId] = useState('');
    const [supplierId, setSupplierId] = useState('');
    const receivable = direction === 'receivable';

    return {
        direction,
        customerId,
        supplierId,
        counterpartyId: receivable ? customerId : supplierId,
        changeDirection: (value: FinanceDirection) => {
            setDirection(value);
            setCustomerId('');
            setSupplierId('');
        },
        setCounterpartyId: (value: string) => {
            if (receivable) {
                setCustomerId(value);
            } else {
                setSupplierId(value);
            }
        },
    };
}

export type FinancePartyState = ReturnType<typeof useFinanceParty>;
