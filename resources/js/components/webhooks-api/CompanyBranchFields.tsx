'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { useTranslation } from '@/contexts/i18n-context';
import { useAccessibleCompanies } from '@/hooks/useAccessibleCompanies';
import { usePermissions } from '@/hooks/usePermissions';
import { getActiveCompanyId } from '@/lib/active-company';
import { useCallback, useMemo } from 'react';
import { useFormContext } from 'react-hook-form';

type NamedOption = { id: number; name?: string; company_id?: number | null };

interface CompanyBranchFieldsProps {
    /** Perusahaan hanya dapat dipilih saat membuat; record yang ada tidak dapat pindah perusahaan. */
    isEdit: boolean;
    branchName?: string | null;
    /** Perusahaan record yang diedit; membatasi pilihan cabang ke perusahaan record tersebut. */
    entityCompanyId?: number | string | null;
    i18nPrefix: 'api_keys' | 'webhooks';
}

/** Cakupan perusahaan + cabang; cabang dikosongkan saat perusahaan berganti. */
export function CompanyBranchFields({
    isEdit,
    branchName,
    entityCompanyId,
    i18nPrefix,
}: Readonly<CompanyBranchFieldsProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const {
        companies,
        enabled: canListCompanies,
        isSuccess: companiesLoaded,
    } = useAccessibleCompanies();
    const form = useFormContext();
    const companyId = (form.watch('company_id') as string) ?? '';

    // Pemilih perusahaan hanya untuk admin multi-perusahaan yang membuat record baru.
    const showCompanyPicker = !isEdit && can('company') && companies.length > 1;

    // Setelah login `active_company_id` kosong sampai EntitySwitcher disentuh; fallback ke
    // perusahaan default (sama dengan EntitySwitcher) agar create default tetap terkunci.
    const fallbackCompanyId = String(
        (companies.find((c) => c.is_default) ?? companies[0])?.id ?? '',
    );

    // Cakupan cabang selalu terkunci pada satu perusahaan: pilihan form, perusahaan record (edit),
    // entitas aktif, atau perusahaan default (create tanpa pilihan).
    let effectiveCompanyId = companyId;
    if (!effectiveCompanyId) {
        effectiveCompanyId = isEdit
            ? String(entityCompanyId ?? '')
            : (getActiveCompanyId() ?? fallbackCompanyId);
    }

    const branchBelongsToCompany = useCallback(
        (branch: NamedOption) => {
            if (!effectiveCompanyId) {
                // Daftar perusahaan belum selesai dimuat: jangan tampilkan cabang lintas perusahaan.
                return !(canListCompanies && !companiesLoaded);
            }

            return String(branch.company_id ?? '') === effectiveCompanyId;
        },
        [effectiveCompanyId, canListCompanies, companiesLoaded],
    );
    // `X-Company-Id` eksplisit agar daftar cabang mengikuti perusahaan yang dipilih di dialog.
    const branchRequestHeaders = useMemo(
        () =>
            effectiveCompanyId
                ? { 'X-Company-Id': effectiveCompanyId }
                : undefined,
        [effectiveCompanyId],
    );

    return (
        <>
            {showCompanyPicker && (
                <AsyncSelectField<NamedOption>
                    name="company_id"
                    label={t(`form_fields.${i18nPrefix}.company`)}
                    url="/api/companies/options?is_active=1"
                    placeholder={t(
                        `form_fields.${i18nPrefix}.company_placeholder`,
                    )}
                    labelFn={(item) => String(item.name ?? item.id)}
                    onItemSelect={() =>
                        form.setValue('branch_id', '', { shouldDirty: true })
                    }
                />
            )}
            {can('branch') && (
                <AsyncSelectField<NamedOption>
                    name="branch_id"
                    label={t(`form_fields.${i18nPrefix}.branch`)}
                    url="/api/branches"
                    placeholder={t(
                        `form_fields.${i18nPrefix}.branch_placeholder`,
                    )}
                    labelFn={(item) => String(item.name ?? item.id)}
                    filterItems={branchBelongsToCompany}
                    requestHeaders={branchRequestHeaders}
                    leadingOption={{
                        value: '',
                        label: t('page.webhooks_api.all_branches'),
                    }}
                    initialLabel={branchName ?? undefined}
                />
            )}
        </>
    );
}
