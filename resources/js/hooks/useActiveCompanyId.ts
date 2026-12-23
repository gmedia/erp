import {
    ACTIVE_COMPANY_CHANGED_EVENT,
    getActiveCompanyId,
} from '@/lib/active-company';
import { useSyncExternalStore } from 'react';

function subscribe(onChange: () => void): () => void {
    window.addEventListener(ACTIVE_COMPANY_CHANGED_EVENT, onChange);

    return () =>
        window.removeEventListener(ACTIVE_COMPANY_CHANGED_EVENT, onChange);
}

/** Entitas aktif; komponen dirender ulang saat pengguna menggantinya. */
export function useActiveCompanyId(): string | null {
    return useSyncExternalStore(subscribe, getActiveCompanyId);
}
