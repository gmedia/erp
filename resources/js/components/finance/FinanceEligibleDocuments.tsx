'use client';

import type { ReactNode } from 'react';
import type { EligibleDocument } from './useEligibleDocuments';

function FinanceNotice({ children }: Readonly<{ children: ReactNode }>) {
    return (
        <p className="rounded-xl bg-secondary/40 px-3 py-4 text-sm text-muted-foreground">
            {children}
        </p>
    );
}

/**
 * Bagian "dokumen yang memenuhi syarat" untuk formulir Kontrabon dan Giro Mundur:
 * judul, pesan kosong/memuat/tidak ada, daftar bergulir, dan footer opsional.
 * Baris dokumen dirender pemanggil (`renderDocument`) karena tiap modul berbeda.
 */
export function FinanceEligibleDocuments({
    title,
    counterpartyId,
    isLoading,
    documents,
    messages,
    renderDocument,
    footer,
}: Readonly<{
    title: string;
    counterpartyId: string;
    isLoading: boolean;
    documents: readonly EligibleDocument[];
    messages: { empty: string; loading: string; none: string };
    renderDocument: (document: EligibleDocument) => ReactNode;
    footer?: ReactNode;
}>) {
    let body: ReactNode;

    if (counterpartyId === '') {
        body = <FinanceNotice>{messages.empty}</FinanceNotice>;
    } else if (isLoading) {
        body = <FinanceNotice>{messages.loading}</FinanceNotice>;
    } else if (documents.length === 0) {
        body = <FinanceNotice>{messages.none}</FinanceNotice>;
    } else {
        body = (
            <div className="max-h-64 space-y-1 overflow-y-auto">
                {documents.map((document) => renderDocument(document))}
            </div>
        );
    }

    return (
        <div className="space-y-2">
            <div className="text-sm font-medium">{title}</div>
            {body}
            {footer}
        </div>
    );
}
