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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';

import {
    EMPLOYMENT_TYPES,
    type EmploymentType,
    type JobVacancy,
} from './types';

type VacancyFormState = {
    code: string;
    title: string;
    description: string;
    employment_type: EmploymentType;
    headcount: string;
    branch_id: string;
    department_id: string;
    position_id: string;
};

function initialState(record: JobVacancy | null): VacancyFormState {
    return {
        code: record?.code ?? '',
        title: record?.title ?? '',
        description: record?.description ?? '',
        employment_type: record?.employment_type ?? 'permanent',
        headcount:
            record?.headcount === null || record?.headcount === undefined
                ? ''
                : String(record.headcount),
        branch_id: record?.branch_id ? String(record.branch_id) : '',
        department_id: record?.department_id
            ? String(record.department_id)
            : '',
        position_id: record?.position_id ? String(record.position_id) : '',
    };
}

function optionalNumber(value: string): number | null {
    return value === '' ? null : Number(value);
}

export function VacancyFormDialog({
    record,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    record: JobVacancy | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [form, setForm] = useState<VacancyFormState>(() =>
        initialState(record),
    );

    const set = <K extends keyof VacancyFormState>(
        key: K,
        value: VacancyFormState[K],
    ) => setForm((previous) => ({ ...previous, [key]: value }));

    const canSubmit = form.code.trim() !== '' && form.title.trim() !== '';

    const submit = () => {
        onSubmit({
            code: form.code.trim(),
            title: form.title.trim(),
            description:
                form.description.trim() === '' ? null : form.description.trim(),
            employment_type: form.employment_type,
            headcount: optionalNumber(form.headcount),
            branch_id: optionalNumber(form.branch_id),
            department_id: optionalNumber(form.department_id),
            position_id: optionalNumber(form.position_id),
        });
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {record
                            ? t('page.recruitment.edit_vacancy')
                            : t('page.recruitment.add_vacancy')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.recruitment.vacancies_description')}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="vacancy-code">
                            {t('page.recruitment.code')}
                        </Label>
                        <Input
                            id="vacancy-code"
                            value={form.code}
                            maxLength={40}
                            onChange={(event) =>
                                set('code', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="vacancy-title">
                            {t('page.recruitment.title')}
                        </Label>
                        <Input
                            id="vacancy-title"
                            value={form.title}
                            maxLength={150}
                            onChange={(event) =>
                                set('title', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.employment_type')}</Label>
                        <Select
                            value={form.employment_type}
                            onValueChange={(value) =>
                                set('employment_type', value as EmploymentType)
                            }
                        >
                            <SelectTrigger>
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {EMPLOYMENT_TYPES.map((type) => (
                                    <SelectItem key={type} value={type}>
                                        {t(
                                            `page.recruitment.employment_${type}`,
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="vacancy-headcount">
                            {t('page.recruitment.headcount')}
                        </Label>
                        <Input
                            id="vacancy-headcount"
                            type="number"
                            min={1}
                            max={9999}
                            value={form.headcount}
                            onChange={(event) =>
                                set('headcount', event.target.value)
                            }
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.branch')}</Label>
                        <AsyncSelect
                            value={form.branch_id}
                            onValueChange={(value) => set('branch_id', value)}
                            url="/api/branches"
                            placeholder={t('page.recruitment.select_branch')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>{t('page.recruitment.department')}</Label>
                        <AsyncSelect
                            value={form.department_id}
                            onValueChange={(value) =>
                                set('department_id', value)
                            }
                            url="/api/departments"
                            placeholder={t(
                                'page.recruitment.select_department',
                            )}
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
                        <Label htmlFor="vacancy-description">
                            {t('page.recruitment.description')}
                        </Label>
                        <Textarea
                            id="vacancy-description"
                            value={form.description}
                            maxLength={5000}
                            onChange={(event) =>
                                set('description', event.target.value)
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
