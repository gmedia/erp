'use client';

import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { LabelText } from '@/components/common/TranslatedText';
import { translatedOptions } from '@/components/common/filters';
import { Button } from '@/components/ui/button';
import { Form } from '@/components/ui/form';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useEmployeeHrProfile,
    useSaveEmployeeHrProfile,
} from '@/hooks/useEmployeeHrProfile';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import { type Employee } from '@/types/employee';
import { PII_FIELDS, type EmployeeHrProfile } from '@/types/hr-profile';
import { Eye, EyeOff } from 'lucide-react';
import { useState } from 'react';
import { EmployeeHrPiiField } from './EmployeeHrPiiField';
import {
    employeeHrProfileSchema,
    JKK_GROUPS,
    MARITAL_STATUSES,
    PTKP_STATUSES,
    TAX_METHODS,
    type EmployeeHrProfileFormData,
} from './employee-hr-profile-schema';

const FORM_ID = 'employee-hr-profile-form';
const L = (key: string, fallback: string) => ({
    key: `page.employees.hr_profile.${key}`,
    fallback,
});

const PTKP_OPTIONS = PTKP_STATUSES.map((value) => ({ value, label: value }));
const MARITAL_OPTIONS = translatedOptions(
    'page.employees.hr_profile.marital.',
    MARITAL_STATUSES.map((value) => [value, value] as const),
);
const TAX_METHOD_OPTIONS = translatedOptions(
    'page.employees.hr_profile.tax_method.',
    TAX_METHODS.map((value) => [value, value] as const),
);
const JKK_OPTIONS = translatedOptions(
    'page.employees.hr_profile.jkk.',
    JKK_GROUPS.map((value) => [value, value] as const),
);

function getDefaults(
    profile: EmployeeHrProfile | null | undefined,
    revealed: boolean,
): EmployeeHrProfileFormData {
    const pii = (field: (typeof PII_FIELDS)[number]) =>
        revealed ? String(profile?.[field] ?? '') : '';

    return {
        ptkp_status:
            (profile?.ptkp_status as EmployeeHrProfileFormData['ptkp_status']) ??
            'TK/0',
        marital_status:
            (profile?.marital_status as EmployeeHrProfileFormData['marital_status']) ??
            'single',
        dependents_count: String(profile?.dependents_count ?? 0),
        tax_calculation_method:
            (profile?.tax_calculation_method as EmployeeHrProfileFormData['tax_calculation_method']) ??
            'gross',
        jkk_risk_group:
            (profile?.jkk_risk_group as EmployeeHrProfileFormData['jkk_risk_group']) ??
            'low',
        is_bpjs_kesehatan_enrolled: profile?.is_bpjs_kesehatan_enrolled ?? true,
        is_bpjs_ketenagakerjaan_enrolled:
            profile?.is_bpjs_ketenagakerjaan_enrolled ?? true,
        bank_name: profile?.bank_name ?? '',
        bank_branch: profile?.bank_branch ?? '',
        bank_account_holder: profile?.bank_account_holder ?? '',
        nik: pii('nik'),
        npwp_16: pii('npwp_16'),
        bpjs_kesehatan_no: pii('bpjs_kesehatan_no'),
        bpjs_ketenagakerjaan_no: pii('bpjs_ketenagakerjaan_no'),
        bank_account_number: pii('bank_account_number'),
    };
}

/**
 * Payload simpan. Field PII yang dibiarkan kosong saat data ter-masking TIDAK dikirim
 * (backend akan menghapus nilai bila kunci dikirim kosong); saat data sudah ditampilkan,
 * kosong berarti hapus nilai.
 */
function buildPayload(
    values: EmployeeHrProfileFormData,
    revealed: boolean,
): Record<string, unknown> {
    const payload: Record<string, unknown> = {
        ptkp_status: values.ptkp_status,
        marital_status: values.marital_status,
        dependents_count: Number(values.dependents_count),
        tax_calculation_method: values.tax_calculation_method,
        jkk_risk_group: values.jkk_risk_group,
        is_bpjs_kesehatan_enrolled: values.is_bpjs_kesehatan_enrolled,
        is_bpjs_ketenagakerjaan_enrolled:
            values.is_bpjs_ketenagakerjaan_enrolled,
        bank_name: values.bank_name || null,
        bank_branch: values.bank_branch || null,
        bank_account_holder: values.bank_account_holder || null,
    };

    for (const field of PII_FIELDS) {
        const typed = values[field].trim();
        if (revealed || typed !== '') {
            payload[field] = typed === '' ? null : typed;
        }
    }

    return payload;
}

interface FormProps {
    employee: Employee;
    profile: EmployeeHrProfile | null | undefined;
    revealed: boolean;
    canEdit: boolean;
    onClose: () => void;
}

function EmployeeHrProfileForm({
    employee,
    profile,
    revealed,
    canEdit,
    onClose,
}: Readonly<FormProps>) {
    const save = useSaveEmployeeHrProfile(employee.ulid, onClose);
    const form = useEntityForm<EmployeeHrProfileFormData, EmployeeHrProfile>({
        schema: employeeHrProfileSchema,
        getDefaults: (item) => getDefaults(item, revealed),
        entity: profile,
    });

    return (
        <Form {...form}>
            <form
                id={FORM_ID}
                onSubmit={form.handleSubmit((values) => {
                    if (!canEdit) return;
                    save.mutate(buildPayload(values, revealed));
                })}
                className="min-h-0 flex-1 overflow-y-auto border-t px-4 pt-4 pb-4"
            >
                <fieldset
                    disabled={!canEdit}
                    className="m-0 min-w-0 space-y-4 border-0 p-0"
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <SelectField
                            name="ptkp_status"
                            label={L('ptkp_status', 'PTKP status')}
                            options={PTKP_OPTIONS}
                            disabled={!canEdit}
                        />
                        <SelectField
                            name="marital_status"
                            label={L('marital_status', 'Marital status')}
                            options={MARITAL_OPTIONS}
                            disabled={!canEdit}
                        />
                        <InputField
                            name="dependents_count"
                            inputMode="numeric"
                            label={L('dependents_count', 'Dependents')}
                        />
                        <SelectField
                            name="tax_calculation_method"
                            label={L('tax_method', 'Tax method')}
                            options={TAX_METHOD_OPTIONS}
                            disabled={!canEdit}
                        />
                    </div>
                    <SelectField
                        name="jkk_risk_group"
                        label={L('jkk_risk_group', 'JKK risk group')}
                        options={JKK_OPTIONS}
                        disabled={!canEdit}
                    />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <SwitchField
                            name="is_bpjs_kesehatan_enrolled"
                            label={L(
                                'bpjs_kesehatan_enrolled',
                                'BPJS Kesehatan',
                            )}
                            disabled={!canEdit}
                        />
                        <SwitchField
                            name="is_bpjs_ketenagakerjaan_enrolled"
                            label={L(
                                'bpjs_ketenagakerjaan_enrolled',
                                'BPJS Ketenagakerjaan',
                            )}
                            disabled={!canEdit}
                        />
                    </div>

                    <p className="pt-2 text-sm font-semibold">
                        <LabelText
                            label={L(
                                'section_identity',
                                'Identity & tax numbers',
                            )}
                        />
                    </p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <EmployeeHrPiiField
                            name="nik"
                            label={L('nik', 'NIK')}
                            masked={profile?.nik_masked}
                            revealed={revealed}
                        />
                        <EmployeeHrPiiField
                            name="npwp_16"
                            label={L('npwp', 'NPWP')}
                            masked={profile?.npwp_16_masked}
                            revealed={revealed}
                        />
                        <EmployeeHrPiiField
                            name="bpjs_kesehatan_no"
                            label={L(
                                'bpjs_kesehatan_no',
                                'BPJS Kesehatan number',
                            )}
                            masked={profile?.bpjs_kesehatan_no_masked}
                            revealed={revealed}
                        />
                        <EmployeeHrPiiField
                            name="bpjs_ketenagakerjaan_no"
                            label={L(
                                'bpjs_ketenagakerjaan_no',
                                'BPJS Ketenagakerjaan number',
                            )}
                            masked={profile?.bpjs_ketenagakerjaan_no_masked}
                            revealed={revealed}
                        />
                    </div>

                    <p className="pt-2 text-sm font-semibold">
                        <LabelText label={L('section_bank', 'Bank account')} />
                    </p>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <InputField
                            name="bank_name"
                            label={L('bank_name', 'Bank name')}
                        />
                        <InputField
                            name="bank_branch"
                            label={L('bank_branch', 'Bank branch')}
                        />
                    </div>
                    <InputField
                        name="bank_account_holder"
                        label={L('bank_account_holder', 'Account holder')}
                    />
                    <EmployeeHrPiiField
                        name="bank_account_number"
                        label={L('bank_account_number', 'Account number')}
                        masked={profile?.bank_account_number_masked}
                        revealed={revealed}
                    />
                </fieldset>
            </form>
            <SheetFooter className="shrink-0 flex-row justify-end border-t bg-background">
                <SaveBar
                    canEdit={canEdit}
                    saving={save.isPending}
                    onClose={onClose}
                />
            </SheetFooter>
        </Form>
    );
}

function SaveBar({
    canEdit,
    saving,
    onClose,
}: Readonly<{ canEdit: boolean; saving: boolean; onClose: () => void }>) {
    const { t } = useTranslation();

    return (
        <>
            <Button type="button" variant="outline" onClick={onClose}>
                {t('common.cancel')}
            </Button>
            {canEdit ? (
                <Button type="submit" form={FORM_ID} disabled={saving}>
                    {saving ? t('common.saving') : t('common.save')}
                </Button>
            ) : null}
        </>
    );
}

/** Isi drawer untuk satu karyawan; dipasang ulang (key) tiap ganti karyawan agar state tidak bocor. */
function EmployeeHrProfileBody({
    employee,
    onClose,
}: Readonly<{ employee: Employee; onClose: () => void }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [revealed, setRevealed] = useState(false);
    const canReveal = can('hr_payroll.view_sensitive');
    const canEdit = can('employee.edit') || can('hr_payroll.edit');
    const { data, isLoading, isError } = useEmployeeHrProfile(
        employee.ulid,
        revealed,
    );

    return (
        <>
            <SheetHeader className="shrink-0">
                <SheetTitle>
                    {t('page.employees.hr_profile.title')} - {employee.name}
                </SheetTitle>
                <SheetDescription>
                    {t('page.employees.hr_profile.description')}
                </SheetDescription>
            </SheetHeader>
            <div className="flex min-h-0 flex-1 flex-col gap-4">
                <div className="mx-4 flex shrink-0 flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/40 p-3">
                    <p className="text-xs text-muted-foreground">
                        {revealed
                            ? t('page.employees.hr_profile.revealed_notice')
                            : t('page.employees.hr_profile.masked_notice')}
                    </p>
                    {canReveal ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setRevealed((current) => !current)}
                        >
                            {revealed ? (
                                <EyeOff className="mr-2 h-4 w-4" />
                            ) : (
                                <Eye className="mr-2 h-4 w-4" />
                            )}
                            {revealed
                                ? t('page.employees.hr_profile.hide_sensitive')
                                : t('page.employees.hr_profile.show_sensitive')}
                        </Button>
                    ) : null}
                </div>
                {isLoading ? (
                    <div
                        className="space-y-3 px-4"
                        data-testid="hr-profile-loading"
                    >
                        <Skeleton className="h-9 w-full" />
                        <Skeleton className="h-9 w-full" />
                        <Skeleton className="h-9 w-full" />
                    </div>
                ) : isError ? (
                    <p className="px-4 text-sm text-destructive-foreground">
                        {t('page.employees.hr_profile.load_failed')}
                    </p>
                ) : (
                    <EmployeeHrProfileForm
                        key={`${employee.id}-${revealed ? 'revealed' : 'masked'}`}
                        employee={employee}
                        profile={data}
                        revealed={revealed}
                        canEdit={canEdit}
                        onClose={onClose}
                    />
                )}
            </div>
        </>
    );
}

/** Drawer Profil HR & PII karyawan (UU PDP): data sensitif ter-masking secara default. */
export function EmployeeHrProfileDrawer({
    employee,
    onClose,
}: Readonly<{ employee: Employee | null; onClose: () => void }>) {
    return (
        <Sheet open={employee !== null} onOpenChange={(o) => !o && onClose()}>
            <SheetContent
                side="right"
                className="w-full gap-0 overflow-hidden sm:max-w-xl"
                data-testid="employee-hr-profile-drawer"
            >
                {employee ? (
                    <EmployeeHrProfileBody
                        key={employee.id}
                        employee={employee}
                        onClose={onClose}
                    />
                ) : null}
            </SheetContent>
        </Sheet>
    );
}
