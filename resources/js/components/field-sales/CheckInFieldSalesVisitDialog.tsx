'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type FormEvent, useEffect, useState } from 'react';

import { CoordinateFields } from './CoordinateFields';
import { type FieldSalesVisitCheckInPayload } from './field-sales-helpers';

type CustomerOption = { id: number; name: string };

type LeadOption = {
    id: number;
    lead_number: string | null;
    company_name: string;
};

type CheckInFieldSalesVisitDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSubmit: (payload: FieldSalesVisitCheckInPayload) => void;
    isLoading: boolean;
};

export function CheckInFieldSalesVisitDialog({
    open,
    onOpenChange,
    onSubmit,
    isLoading,
}: Readonly<CheckInFieldSalesVisitDialogProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [customerId, setCustomerId] = useState('');
    const [leadId, setLeadId] = useState('');
    const [purpose, setPurpose] = useState('');
    const [notes, setNotes] = useState('');
    const [latitude, setLatitude] = useState('');
    const [longitude, setLongitude] = useState('');
    const [accuracy, setAccuracy] = useState('');
    const [consent, setConsent] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        setCustomerId('');
        setLeadId('');
        setPurpose('');
        setNotes('');
        setLatitude('');
        setLongitude('');
        setAccuracy('');
        setConsent(false);
        setFormError(null);
    }, [open]);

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

        const parsedAccuracy =
            accuracy.trim() === '' ? undefined : Number(accuracy);

        if (
            parsedAccuracy !== undefined &&
            (!Number.isFinite(parsedAccuracy) || parsedAccuracy < 0)
        ) {
            setFormError(t('field_sales.page.check_in.coordinates_required'));
            return;
        }

        if (!consent) {
            setFormError(t('field_sales.page.check_in.consent_required'));
            return;
        }

        setFormError(null);
        onSubmit({
            ...(customerId ? { customer_id: Number(customerId) } : {}),
            ...(leadId ? { crm_lead_id: Number(leadId) } : {}),
            purpose: purpose.trim() || null,
            notes: notes.trim() || null,
            check_in_lat: lat,
            check_in_lng: lng,
            ...(parsedAccuracy !== undefined
                ? { check_in_accuracy_m: parsedAccuracy }
                : {}),
            consent_given: true,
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
                        {t('field_sales.page.check_in.title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('field_sales.page.check_in.description')}
                    </DialogDescription>
                </DialogHeader>

                <form className="grid gap-3" onSubmit={handleSubmit}>
                    {can('customer') && (
                        <div className="grid gap-1">
                            <Label>
                                {t('field_sales.page.check_in.customer')}
                            </Label>
                            <AsyncSelect<CustomerOption>
                                value={customerId || undefined}
                                onValueChange={setCustomerId}
                                url="/api/customers"
                                label={t('field_sales.page.check_in.customer')}
                                placeholder={t(
                                    'field_sales.page.check_in.select_customer',
                                )}
                                labelFn={(customer) => customer.name}
                                valueFn={(customer) => String(customer.id)}
                            />
                        </div>
                    )}

                    {can('crm_lead') && (
                        <div className="grid gap-1">
                            <Label>{t('field_sales.page.check_in.lead')}</Label>
                            <AsyncSelect<LeadOption>
                                value={leadId || undefined}
                                onValueChange={setLeadId}
                                url="/api/crm-leads"
                                label={t('field_sales.page.check_in.lead')}
                                placeholder={t(
                                    'field_sales.page.check_in.select_lead',
                                )}
                                labelFn={(lead) =>
                                    [lead.lead_number, lead.company_name]
                                        .filter(Boolean)
                                        .join(' — ')
                                }
                                valueFn={(lead) => String(lead.id)}
                            />
                        </div>
                    )}

                    <div className="grid gap-1">
                        <Label htmlFor="field-sales-checkin-purpose">
                            {t('field_sales.page.check_in.purpose')}
                        </Label>
                        <Input
                            id="field-sales-checkin-purpose"
                            value={purpose}
                            onChange={(event) => setPurpose(event.target.value)}
                            placeholder={t(
                                'field_sales.page.check_in.purpose_placeholder',
                            )}
                            maxLength={255}
                        />
                    </div>

                    <div className="grid gap-1">
                        <Label htmlFor="field-sales-checkin-notes">
                            {t('field_sales.page.check_in.notes')}
                        </Label>
                        <Textarea
                            id="field-sales-checkin-notes"
                            value={notes}
                            onChange={(event) => setNotes(event.target.value)}
                            placeholder={t(
                                'field_sales.page.check_in.notes_placeholder',
                            )}
                            rows={3}
                        />
                    </div>

                    <CoordinateFields
                        idPrefix="field-sales-checkin"
                        latitude={latitude}
                        longitude={longitude}
                        accuracy={accuracy}
                        onLatitudeChange={setLatitude}
                        onLongitudeChange={setLongitude}
                        onAccuracyChange={setAccuracy}
                        disabled={isLoading}
                    />

                    <div className="flex items-start gap-2">
                        <Checkbox
                            id="field-sales-checkin-consent"
                            checked={consent}
                            onCheckedChange={(checked) =>
                                setConsent(checked === true)
                            }
                            disabled={isLoading}
                        />
                        <Label
                            htmlFor="field-sales-checkin-consent"
                            className="text-sm leading-snug font-normal"
                        >
                            {t('field_sales.page.check_in.consent')}
                        </Label>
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
                            {t('field_sales.page.check_in.submit')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
