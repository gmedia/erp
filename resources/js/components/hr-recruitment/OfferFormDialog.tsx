'use client';

import { useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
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
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';

import type { JobApplicant, JobOffer } from './types';

type OfferFormState = {
    job_applicant_id: string;
    position_id: string;
    salary: string;
    notes: string;
};

function initialState(record: JobOffer | null): OfferFormState {
    return {
        job_applicant_id: record ? String(record.job_applicant_id) : '',
        position_id: record?.position_id ? String(record.position_id) : '',
        salary: record?.salary ?? '',
        notes: record?.notes ?? '',
    };
}

export function OfferFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: JobOffer | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<OfferFormState>(() =>
        initialState(record),
    );

    const set = <K extends keyof OfferFormState>(
        key: K,
        value: OfferFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const salary = Number(form.salary);
    const canSubmit =
        form.job_applicant_id !== '' &&
        form.salary.trim() !== '' &&
        Number.isFinite(salary) &&
        salary >= 0;

    const submit = () => {
        onSubmit({
            job_applicant_id: Number(form.job_applicant_id),
            position_id:
                form.position_id === '' ? null : Number(form.position_id),
            salary,
            notes: form.notes.trim() === '' ? null : form.notes.trim(),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('page.recruitment.edit_offer')
                            : t('page.recruitment.add_offer')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.recruitment.offers_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">
                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.applicant')}</Label>
                        <AsyncSelect
                            value={form.job_applicant_id}
                            onValueChange={(value) =>
                                set('job_applicant_id', value)
                            }
                            url="/api/job-applicants"
                            placeholder={t('page.recruitment.select_applicant')}
                            labelFn={(item: JobApplicant) =>
                                `${item.name} (${item.email})`
                            }
                            disabled={record !== null}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.position')}</Label>
                        <AsyncSelect
                            value={form.position_id}
                            onValueChange={(value) => set('position_id', value)}
                            url="/api/positions"
                            placeholder={t('page.recruitment.select_position')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="offer-salary">
                            {t('page.recruitment.salary')}
                        </Label>
                        <Input
                            id="offer-salary"
                            type="number"
                            min={0}
                            step="0.01"
                            value={form.salary}
                            onChange={(event) =>
                                set('salary', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="offer-notes">
                            {t('page.recruitment.notes')}
                        </Label>
                        <Textarea
                            id="offer-notes"
                            value={form.notes}
                            maxLength={5000}
                            onChange={(event) =>
                                set('notes', event.target.value)
                            }
                        />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={onClose}
                        disabled={isSaving}
                    >
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} disabled={!canSubmit || isSaving}>
                        {t('common.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
