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

import { CoordinateFields } from './CoordinateFields';
import {
    type FieldSalesVisit,
    type FieldSalesVisitCheckOutPayload,
} from './field-sales-helpers';

type CheckOutFieldSalesVisitDialogProps = {
    visit: FieldSalesVisit | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (payload: FieldSalesVisitCheckOutPayload) => void;
    isLoading: boolean;
};

export function CheckOutFieldSalesVisitDialog({
    visit,
    open,
    onOpenChange,
    onSubmit,
    isLoading,
}: Readonly<CheckOutFieldSalesVisitDialogProps>) {
    const { t } = useTranslation();
    const [latitude, setLatitude] = useState('');
    const [longitude, setLongitude] = useState('');
    const [notes, setNotes] = useState('');
    const [formError, setFormError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        setLatitude('');
        setLongitude('');
        setNotes(visit?.notes ?? '');
        setFormError(null);
    }, [open, visit]);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const lat = Number(latitude);
        const lng = Number(longitude);

        if (
            latitude.trim() === '' ||
            longitude.trim() === '' ||
            !Number.isFinite(lat) ||
            !Number.isFinite(lng) ||
            lat < -90 ||
            lat > 90 ||
            lng < -180 ||
            lng > 180
        ) {
            setFormError(t('field_sales.page.check_in.coordinates_required'));
            return;
        }

        setFormError(null);
        onSubmit({
            status: 'completed',
            check_out_lat: lat,
            check_out_lng: lng,
            ...(notes.trim() ? { notes: notes.trim() } : {}),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-h-[90dvh] overflow-y-auto sm:max-w-lg"
                closeLabel={t('common.close')}
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('field_sales.page.check_out.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('field_sales.page.check_out.description')}
                    </DialogDescription>
                </DialogHeader>

                <form className="grid gap-3" onSubmit={handleSubmit}>
                    <CoordinateFields
                        idPrefix="field-sales-checkout"
                        latitude={latitude}
                        longitude={longitude}
                        onLatitudeChange={setLatitude}
                        onLongitudeChange={setLongitude}
                        disabled={isLoading}
                    />

                    <div className="grid gap-1">
                        <Label htmlFor="field-sales-checkout-notes">
                            {t('field_sales.page.check_out.notes')}
                        </Label>
                        <Textarea
                            id="field-sales-checkout-notes"
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                            placeholder={t(
                                'field_sales.page.check_out.notes_placeholder',
                            )}
                            rows={3}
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
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={isLoading}>
                            {t('field_sales.page.check_out.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
