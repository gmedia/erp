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
    const { companies } = useAccessibleCompanies();
    const form = useFormContext();
    const companyId = (form.watch('company_id') as string) ?? '';

    // Pemilih perusahaan hanya untuk admin multi-perusahaan yang membuat record baru.
    const showCompanyPicker = !isEdit && can('company') && companies.length > 1;

    // Cakupan cabang selalu terkunci pada satu perusahaan: pilihan form, perusahaan record (edit),
    // atau entitas aktif (create tanpa pilihan).
    const effectiveCompanyId =
        companyId ||
        (isEdit ? String(entityCompanyId ?? '') : (getActiveCompanyId() ?? ''));

    const branchBelongsToCompany = useCallback(
        (branch: NamedOption) =>
            !effectiveCompanyId ||
            String(branch.company_id ?? '') === effectiveCompanyId,
        [effectiveCompanyId],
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
                    url="/api/companies?is_active=1"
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
