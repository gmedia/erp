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
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { useState } from 'react';
import { toast } from 'sonner';
import { ui, type BlanketAgreement } from './blanket-agreements-types';

interface CloseBlanketAgreementDialogProps {
    agreement: BlanketAgreement;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (reason: string) => Promise<void> | void;
}

export function CloseBlanketAgreementDialog({
    agreement,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<CloseBlanketAgreementDialogProps>) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');

    const handleSubmit = async () => {
        if (reason.trim() === '') {
            toast.error(ui(t, 'close.reason_required'));
            return;
        }

        try {
            await onSubmit(reason.trim());
        } catch {
            // Error toast ditangani pemanggil; dialog tetap terbuka.
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="sm:max-w-lg"
                data-testid="blanket-agreement-close-dialog"
            >
                <DialogHeader>
                    <DialogTitle>{ui(t, 'close.title')}</DialogTitle>
                    <DialogDescription>
                        {ui(t, 'close.description', {
                            number: agreement.number,
                        })}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-1.5">
                    <Label htmlFor="bpa-close-reason">
                        {ui(t, 'close.reason')}
                    </Label>
                    <Textarea
                        id="bpa-close-reason"
                        rows={3}
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {ui(t, 'close.cancel')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => void handleSubmit()}
                        disabled={isSaving}
                        data-testid="blanket-agreement-close-submit"
                    >
                        {ui(t, isSaving ? 'close.submitting' : 'close.submit')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
