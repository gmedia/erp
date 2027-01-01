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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState, type FormEvent } from 'react';
import { toast } from 'sonner';
import {
    AUTO_DOC_LINKS_QUERY_KEY,
    AUTO_DOC_RULES_ENDPOINT,
    type AutoDocRule,
} from './types';

export type MirrorKind = 'po' | 'invoice';

interface MirrorDialogProps {
    rule: AutoDocRule;
    kind: MirrorKind;
    onClose: () => void;
}

export function MirrorDialog({
    rule,
    kind,
    onClose,
}: Readonly<MirrorDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [documentUlid, setDocumentUlid] = useState('');
    const [error, setError] = useState<string | null>(null);
    const isPo = kind === 'po';
    const fieldName = isPo ? 'purchase_order_ulid' : 'customer_invoice_ulid';
    const endpoint = `${AUTO_DOC_RULES_ENDPOINT}/${rule.ulid}/${isPo ? 'mirror-purchase-order' : 'mirror-customer-invoice'}`;

    const mutation = useMutation({
        mutationFn: async (ulid: string) =>
            axios.post(endpoint, { [fieldName]: ulid }),
        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: AUTO_DOC_LINKS_QUERY_KEY,
            });
            toast.success(
                t('intercompany_auto_docs.toast.mirror_success', {
                    target: t(
                        isPo
                            ? 'intercompany_auto_docs.target_type.sales_order'
                            : 'intercompany_auto_docs.target_type.supplier_bill',
                    ),
                }),
            );
            onClose();
        },
        onError: (mutationError) => {
            const message = parseApiError(mutationError).message;
            setError(message);
            toast.error(message);
        },
    });

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const trimmed = documentUlid.trim();

        if (trimmed === '') {
            setError(t('intercompany_auto_docs.mirror.required'));
            return;
        }

        setError(null);
        mutation.mutate(trimmed);
    };

    return (
        <Dialog
            open
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                }
            }}
        >
            <DialogContent
                mobileFullscreen
                closeLabel={t('common.close')}
                className="max-h-dvh overflow-y-auto sm:max-h-[90vh] sm:max-w-lg"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t(
                            isPo
                                ? 'intercompany_auto_docs.mirror.po_title'
                                : 'intercompany_auto_docs.mirror.invoice_title',
                        )}
                    </DialogTitle>
                    <DialogDescription>
                        {t(
                            isPo
                                ? 'intercompany_auto_docs.mirror.po_description'
                                : 'intercompany_auto_docs.mirror.invoice_description',
                        )}
                    </DialogDescription>
                </DialogHeader>

                <form className="space-y-4" onSubmit={submit}>
                    <div className="space-y-1.5">
                        <Label htmlFor="mirror-document-ulid">
                            {t(
                                isPo
                                    ? 'intercompany_auto_docs.mirror.purchase_order_ulid'
                                    : 'intercompany_auto_docs.mirror.customer_invoice_ulid',
                            )}
                        </Label>
                        <Input
                            id="mirror-document-ulid"
                            value={documentUlid}
                            onChange={(event) => {
                                setDocumentUlid(event.target.value);
                                setError(null);
                            }}
                            placeholder={t(
                                'intercompany_auto_docs.mirror.ulid_placeholder',
                            )}
                            aria-invalid={error ? true : undefined}
                            autoComplete="off"
                        />
                        {error ? (
                            <p
                                role="alert"
                                className="text-xs text-destructive-foreground"
                            >
                                {error}
                            </p>
                        ) : null}
                    </div>

                    <DialogFooter className="max-sm:flex-row max-sm:justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                            disabled={mutation.isPending}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={mutation.isPending}>
                            {mutation.isPending
                                ? t('common.saving')
                                : t(
                                      isPo
                                          ? 'intercompany_auto_docs.mirror.submit_po'
                                          : 'intercompany_auto_docs.mirror.submit_invoice',
                                  )}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
