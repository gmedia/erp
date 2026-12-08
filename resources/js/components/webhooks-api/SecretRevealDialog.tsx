'use client';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Check, Copy, TriangleAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

export interface SecretRevealDialogProps {
    /** Secret plaintext; null = dialog tertutup. Hanya hidup di state React, tidak pernah disimpan. */
    secret: string | null;
    title: string;
    description: string;
    warning: string;
    /** Catatan tambahan (mis. jendela rotasi secret lama). */
    notice?: string | null;
    copyLabel: string;
    copiedMessage: string;
    copyFailedMessage: string;
    closeLabel: string;
    testIdPrefix: string;
    onClose: () => void;
}

/** Tampil-sekali untuk plaintext API key / signing secret (tanpa persist ke localStorage). */
export function SecretRevealDialog({
    secret,
    title,
    description,
    warning,
    notice,
    copyLabel,
    copiedMessage,
    copyFailedMessage,
    closeLabel,
    testIdPrefix,
    onClose,
}: Readonly<SecretRevealDialogProps>) {
    // Hanya flag boolean: plaintext secret tidak pernah disalin ke state hook lain.
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (secret === null) setCopied(false);
    }, [secret]);

    const handleCopy = async () => {
        if (secret === null) return;
        try {
            await navigator.clipboard.writeText(secret);
            setCopied(true);
            toast.success(copiedMessage);
        } catch {
            setCopied(false);
            toast.error(copyFailedMessage);
        }
    };

    return (
        <Dialog
            open={secret !== null}
            onOpenChange={(next) => {
                if (!next) onClose();
            }}
        >
            <DialogContent
                mobileFullscreen
                data-testid={`${testIdPrefix}-dialog`}
                onInteractOutside={(event) => event.preventDefault()}
                onEscapeKeyDown={(event) => event.preventDefault()}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <div className="flex items-start gap-2 rounded-md border border-warning/30 bg-warning-soft p-3 text-sm text-warning">
                    <TriangleAlert
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <p>{warning}</p>
                </div>
                {notice ? (
                    <p
                        className="rounded-md border border-info/30 bg-info/10 p-3 text-sm text-info"
                        data-testid={`${testIdPrefix}-notice`}
                    >
                        {notice}
                    </p>
                ) : null}
                <div className="flex min-w-0 items-center gap-2">
                    <code
                        className="min-w-0 flex-1 rounded-md bg-muted px-3 py-2 font-mono text-xs break-all"
                        data-testid={`${testIdPrefix}-value`}
                    >
                        {secret}
                    </code>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="shrink-0 max-md:h-11"
                        onClick={() => void handleCopy()}
                        data-testid={`${testIdPrefix}-copy`}
                    >
                        {copied ? (
                            <Check
                                className="size-4 text-success"
                                aria-hidden="true"
                            />
                        ) : (
                            <Copy className="size-4" aria-hidden="true" />
                        )}
                        {copyLabel}
                    </Button>
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        onClick={onClose}
                        className="max-sm:h-11"
                    >
                        {closeLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
