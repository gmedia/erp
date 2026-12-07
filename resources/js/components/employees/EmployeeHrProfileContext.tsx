'use client';

import { type Employee } from '@/types/employee';
import {
    createContext,
    useContext,
    useMemo,
    useState,
    type ReactNode,
} from 'react';
import { EmployeeHrProfileDrawer } from './EmployeeHrProfileDrawer';

interface EmployeeHrProfileContextValue {
    open: (employee: Employee) => void;
}

const EmployeeHrProfileContext =
    createContext<EmployeeHrProfileContextValue | null>(null);

/** Menyediakan `open(employee)` untuk menu aksi baris dan merender drawer Profil HR. */
export function EmployeeHrProfileProvider({
    children,
}: Readonly<{ children: ReactNode }>) {
    const [target, setTarget] = useState<Employee | null>(null);
    const value = useMemo(() => ({ open: setTarget }), []);

    return (
        <EmployeeHrProfileContext.Provider value={value}>
            {children}
            <EmployeeHrProfileDrawer
                employee={target}
                onClose={() => setTarget(null)}
            />
        </EmployeeHrProfileContext.Provider>
    );
}

export function useEmployeeHrProfileDrawer(): EmployeeHrProfileContextValue {
    const context = useContext(EmployeeHrProfileContext);
    if (!context) {
        throw new Error(
            'useEmployeeHrProfileDrawer must be used within EmployeeHrProfileProvider',
        );
    }
    return context;
}
