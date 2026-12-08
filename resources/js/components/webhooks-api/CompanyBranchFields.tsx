'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { useCallback } from 'react';
import { useFormContext } from 'react-hook-form';

type NamedOption = { id: number; name?: string; company_id?: number | null };

interface CompanyBranchFieldsProps {
    /** Perusahaan hanya dapat dipilih saat membuat; record yang ada tidak dapat pindah perusahaan. */
    isEdit: boolean;
    branchName?: string | null;
    i18nPrefix: 'api_keys' | 'webhooks';
}

/** Cakupan perusahaan + cabang; cabang dikosongkan saat perusahaan berganti. */
export function CompanyBranchFields({
    isEdit,
    branchName,
    i18nPrefix,
}: Readonly<CompanyBranchFieldsProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const form = useFormContext();
    const companyId = form.watch('company_id') as string;

    const branchBelongsToCompany = useCallback(
        (branch: NamedOption) =>
            !companyId || String(branch.company_id ?? '') === companyId,
        [companyId],
    );

    return (
        <>
            {!isEdit && can('company') && (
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
                    initialLabel={branchName ?? undefined}
                />
            )}
        </>
    );
}
