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
import { type FormEvent, useEffect, useState } from 'react';

import { type FieldSalesVisit } from './field-sales-helpers';

type CancelFieldSalesVisitDialogProps = {
    visit: FieldSalesVisit | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (reason: string) => void;
    isLoading: boolean;
};

export function CancelFieldSalesVisitDialog({
    visit,
    open,
    onOpenChange,
    onSubmit,
    isLoading,
}: Readonly<CancelFieldSalesVisitDialogProps>) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');
    const [formError, setFormError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        setReason('');
        setFormError(null);
    }, [open, visit]);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (reason.trim() === '') {
            setFormError(t('field_sales.page.cancel.reason_required'));
            return;
        }

        setFormError(null);
        onSubmit(reason.trim());
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-h-[90dvh] overflow-y-auto sm:max-w-md"
                closeLabel={t('common.close')}
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('field_sales.page.cancel.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('field_sales.page.cancel.description')}
                    </DialogDescription>
                </DialogHeader>

                <form className="grid gap-3" onSubmit={handleSubmit}>
                    <div className="grid gap-1">
                        <Label htmlFor="field-sales-cancel-reason">
                            {t('field_sales.page.cancel.reason')}
                        </Label>
                        <Textarea
                            id="field-sales-cancel-reason"
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            placeholder={t(
                                'field_sales.page.cancel.reason_placeholder',
                            )}
                            rows={3}
                            disabled={isLoading}
                        />
                    </div>

                    {formError && (
                        <p
                            role="alert"
                            className="text-sm text-destructive-foreground"
                        >
                            {formError}
                        </p>
                    )}

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                            disabled={isLoading}
                        >
                            {t('field_sales.page.cancel.keep')}
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={isLoading}
                        >
                            {t('field_sales.page.cancel.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
