'use client';

import {
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import type { ReactNode } from 'react';

interface SupportTicketFormShellProps {
    isEdit: boolean;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: () => void;
    formError: string | null;
    keyPrefix: string;
    size?: 'md' | 'lg' | 'xl';
    children: ReactNode;
}

/**
 * Cangkang dialog form Support Ticket. Judul dan deskripsi dibentuk dari
 * `keyPrefix` (`<prefix>.edit_title` / `.create_title`, dan seterusnya).
 */
export function SupportTicketFormShell({
    isEdit,
    isSaving,
    onClose,
    onSubmit,
    formError,
    keyPrefix,
    size,
    children,
}: Readonly<SupportTicketFormShellProps>) {
    const { t } = useTranslation();

    return (
        <FinanceFormDialog
            title={t(`${keyPrefix}.${isEdit ? 'edit_title' : 'create_title'}`)}
            description={t(
                `${keyPrefix}.${isEdit ? 'edit_description' : 'create_description'}`,
            )}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={onSubmit}
            size={size}
        >
            <FinanceFormError message={formError} />
            {children}
        </FinanceFormDialog>
    );
}
