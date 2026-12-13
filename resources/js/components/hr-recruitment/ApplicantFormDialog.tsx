'use client';

import { useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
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
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';

import type { JobApplicant } from './types';

export const RECRUITMENT_RESUME_PURPOSE = 'recruitment_resume';

type ApplicantFormState = {
    job_vacancy_id: string;
    name: string;
    email: string;
    phone: string;
    source: string;
    notes: string;
};

function initialState(
    record: JobApplicant | null,
    vacancyId: string,
): ApplicantFormState {
    return {
        job_vacancy_id: record ? String(record.job_vacancy_id) : vacancyId,
        name: record?.name ?? '',
        email: record?.email ?? '',
        phone: record?.phone ?? '',
        source: record?.source ?? '',
        notes: record?.notes ?? '',
    };
}

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export function ApplicantFormDialog({
    record,
    defaultVacancyId,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: JobApplicant | null;
    defaultVacancyId: string;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<ApplicantFormState>(() =>
        initialState(record, defaultVacancyId),
    );
    const [resume, setResume] = useState<ChunkedUploadResult | null>(null);

    const set = <K extends keyof ApplicantFormState>(
        key: K,
        value: ApplicantFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const canSubmit =
        form.job_vacancy_id !== '' &&
        form.name.trim() !== '' &&
        EMAIL_PATTERN.test(form.email.trim());

    const submit = () => {
        const payload: Record<string, unknown> = {
            job_vacancy_id: Number(form.job_vacancy_id),
            name: form.name.trim(),
            email: form.email.trim(),
            phone: form.phone.trim() === '' ? null : form.phone.trim(),
            source: form.source.trim() === '' ? null : form.source.trim(),
            notes: form.notes.trim() === '' ? null : form.notes.trim(),
        };

        if (resume !== null) {
            payload.resume_upload_id = resume.uploadId;
        }

        onSubmit(payload);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('page.recruitment.edit_applicant')
                            : t('page.recruitment.add_applicant')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.recruitment.applicants_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">
                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.vacancy')}</Label>
                        <AsyncSelect
                            value={form.job_vacancy_id}
                            onValueChange={(value) =>
                                set('job_vacancy_id', value)
                            }
                            url="/api/job-vacancies"
                            placeholder={t('page.recruitment.select_vacancy')}
                            labelFn={(item: { title: string; code: string }) =>
                                `${item.code} - ${item.title}`
                            }
                            disabled={record !== null}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="applicant-name">
                            {t('page.recruitment.name')}
                        </Label>
                        <Input
                            id="applicant-name"
                            value={form.name}
                            maxLength={150}
                            onChange={(event) =>
                                set('name', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="applicant-email">
                            {t('page.recruitment.email')}
                        </Label>
                        <Input
                            id="applicant-email"
                            type="email"
                            value={form.email}
                            maxLength={150}
                            onChange={(event) =>
                                set('email', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="applicant-phone">
                            {t('page.recruitment.phone')}
                        </Label>
                        <Input
                            id="applicant-phone"
                            value={form.phone}
                            maxLength={30}
                            onChange={(event) =>
                                set('phone', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="applicant-source">
                            {t('page.recruitment.source')}
                        </Label>
                        <Input
                            id="applicant-source"
                            value={form.source}
                            maxLength={30}
                            onChange={(event) =>
                                set('source', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.resume')}</Label>
                        <ChunkedFileInput
                            id="applicant-resume"
                            purpose={RECRUITMENT_RESUME_PURPOSE}
                            value={resume}
                            onChange={setResume}
                            accept="application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                            maxMb={5}
                            hint={t('page.recruitment.resume_hint')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="applicant-notes">
                            {t('page.recruitment.notes')}
                        </Label>
                        <Textarea
                            id="applicant-notes"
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
