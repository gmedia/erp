'use client';

import { useState, type ReactNode } from 'react';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { type TreasuryDocumentFlow } from '@/components/treasury/useTreasuryDocumentFlow';
import { Button } from '@/components/ui/button';

export interface TreasuryInputDialogContext {
    /** Tutup dialog masukan tanpa menyimpan. */
    onClose: () => void;
    /** Aksi sukses: tutup dialog masukan dan modal detail. */
    onSuccess: () => void;
}

interface TreasuryDocumentDetailProps<
    T extends { id: number; ulid: string; status: string },
    A extends string,
> {
    open: boolean;
    onClose: () => void;
    title: string;
    description: string;
    item: T;
    flow: TreasuryDocumentFlow<T, A>;
    viaEss: boolean;
    renderInputDialog?: (
        action: A,
        context: TreasuryInputDialogContext,
    ) => ReactNode;
    children: ReactNode;
}

/**
 * Modal detail dokumen Treasury: isi detail + tombol aksi workflow (izin & status) dengan dialog
 * konfirmasi. Modal detail menutup otomatis setelah aksi sukses; daftar disegarkan oleh flow.
 */
export function TreasuryDocumentDetail<
    T extends { id: number; ulid: string; status: string },
    A extends string,
>({
    open,
    onClose,
    title,
    description,
    item,
    flow,
    viaEss,
    renderInputDialog,
    children,
}: Readonly<TreasuryDocumentDetailProps<T, A>>) {
    const [confirming, setConfirming] = useState<A | null>(null);
    const [inputting, setInputting] = useState<A | null>(null);
    const actions = flow.availableFor(item, viaEss);

    const handleConfirm = async () => {
        if (confirming && (await flow.run(item, confirming, viaEss))) {
            setConfirming(null);
            onClose();
        }
    };

    return (
        <>
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={title}
                description={description}
                contentClassName="sm:max-w-2xl"
                footer={actions.map(({ action, input }) => (
                    <Button
                        key={action}
                        type="button"
                        variant="outline"
                        onClick={() =>
                            input ? setInputting(action) : setConfirming(action)
                        }
                    >
                        {flow.labelOf(action)}
                    </Button>
                ))}
            >
                {children}
            </ViewModalShell>

            <StatusActionDialog
                config={
                    confirming
                        ? flow.confirmConfig(item, confirming)
                        : undefined
                }
                processing={flow.processing}
                processingLabel={
                    confirming ? flow.processingLabelOf(confirming) : ''
                }
                onConfirm={() => void handleConfirm()}
                onCancel={() => setConfirming(null)}
            />

            {inputting &&
                renderInputDialog?.(inputting, {
                    onClose: () => setInputting(null),
                    onSuccess: () => {
                        setInputting(null);
                        onClose();
                    },
                })}
        </>
    );
}
