'use client';

import { memo, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import { CONSOLIDATION_METHODS, type Company } from '@/types/company';
import {
    companyFormSchema,
    type CompanyFormData,
} from '@/utils/company-schemas';
import { AlertCircleIcon } from 'lucide-react';
import {
    COMPANIES_API,
    COMPANY_LOGO_PURPOSE,
    companyOptionLabel,
    getCompanyFormDefaults,
} from './company-helpers';

interface CompanyFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: Company | null;
    onSubmit: (data: CompanyFormData) => void;
    isLoading?: boolean;
    /** Pesan error hierarki (422 siklus) dari server; ditampilkan sebagai banner inline. */
    serverError?: string | null;
}

const FP = 'form_fields.companies';

function label(key: string, fallback: string) {
    return { key: `${FP}.${key}`, fallback };
}

/** Logo memakai chunk upload (Rule 9): form hanya menyimpan `logo_upload_id`. */
function LogoField({
    hasExistingLogo,
}: Readonly<{ hasExistingLogo: boolean }>) {
    const { t } = useTranslation();
    const { setValue } = useFormContext<CompanyFormData>();
    const [upload, setUpload] = useState<ChunkedUploadResult | null>(null);

    const handleChange = (result: ChunkedUploadResult | null) => {
        setUpload(result);
        setValue('logo_upload_id', result?.uploadId ?? '', {
            shouldDirty: true,
        });
    };

    return (
        <div className="space-y-1">
            <p className="text-sm font-medium">{t(`${FP}.logo`)}</p>
            {hasExistingLogo && upload === null ? (
                <p className="text-xs text-muted-foreground">
                    {t(`${FP}.logo_attached`)}
                </p>
            ) : null}
            <ChunkedFileInput
                purpose={COMPANY_LOGO_PURPOSE}
                value={upload}
                accept="image/png,image/jpeg,image/webp,image/svg+xml"
                maxMb={2}
                hint={t(`${FP}.logo_hint`)}
                onChange={handleChange}
            />
        </div>
    );
}

function CompanyFormFields({ entity }: Readonly<{ entity?: Company | null }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const methodOptions = CONSOLIDATION_METHODS.map((method) => ({
        value: method,
        label: {
            key: `page.companies.consolidation_${method}`,
            fallback: method,
        },
    }));

    return (
        <>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="code"
                    label={label('code', 'Code')}
                    placeholder={label('code_placeholder', 'e.g., NDS-01')}
                    maxLength={30}
                />
                <InputField
                    name="name"
                    label={label('name', 'Name')}
                    placeholder={label('name_placeholder', 'Company name')}
                />
            </div>
            <InputField
                name="legal_name"
                label={label('legal_name', 'Legal name')}
                placeholder={label('legal_name_placeholder', 'Legal name')}
            />
            <h3 className="text-sm font-semibold text-foreground">
                {t(`${FP}.section_hierarchy`)}
            </h3>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <AsyncSelectField
                    name="parent_company_id"
                    label={label('parent_company', 'Parent company')}
                    url={COMPANIES_API}
                    labelFn={companyOptionLabel}
                    initialLabel={
                        entity?.parent_company
                            ? companyOptionLabel(entity.parent_company)
                            : undefined
                    }
                    // Perusahaan sendiri tidak boleh menjadi induknya; siklus lain ditolak server (422).
                    filterItems={(item) =>
                        (item as { id?: number }).id !== entity?.id
                    }
                    // Induk hanya boleh diganti admin lintas perusahaan (server menolak dengan 403).
                    disabled={!can('view_all_companies')}
                    placeholder={label(
                        'parent_company_placeholder',
                        'None (top-level entity)',
                    )}
                    leadingOption={{
                        value: '',
                        label: t(`${FP}.parent_company_placeholder`),
                    }}
                />
                <InputField
                    name="ownership_percentage"
                    label={label('ownership_percentage', 'Ownership (%)')}
                    inputMode="decimal"
                />
            </div>
            <h3 className="text-sm font-semibold text-foreground">
                {t(`${FP}.section_consolidation`)}
            </h3>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="consolidation_method"
                    label={label(
                        'consolidation_method',
                        'Consolidation method',
                    )}
                    options={methodOptions}
                />
                <AsyncSelectField
                    name="base_currency_id"
                    label={label('base_currency', 'Base currency')}
                    url="/api/currencies"
                    labelFn={companyOptionLabel}
                    initialLabel={
                        entity?.base_currency
                            ? companyOptionLabel(entity.base_currency)
                            : undefined
                    }
                    placeholder={label(
                        'base_currency_placeholder',
                        'Select currency',
                    )}
                />
                <DatePickerField
                    name="acquisition_date"
                    label={label('acquisition_date', 'Acquisition date')}
                />
                <InputField
                    name="acquisition_exchange_rate"
                    label={label(
                        'acquisition_exchange_rate',
                        'Acquisition exchange rate',
                    )}
                    placeholder={label(
                        'acquisition_exchange_rate_placeholder',
                        'e.g., 15500',
                    )}
                    inputMode="decimal"
                />
            </div>
            <h3 className="text-sm font-semibold text-foreground">
                {t(`${FP}.section_tax`)}
            </h3>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="tax_id"
                    label={label('tax_id', 'NPWP (16 digits)')}
                    placeholder={label('tax_id_placeholder', '16-digit NPWP')}
                    inputMode="numeric"
                    maxLength={16}
                />
                <SwitchField
                    name="is_pkp"
                    label={label('is_pkp', 'Taxable Entrepreneur (PKP)')}
                />
            </div>
            <SwitchField
                name="is_active"
                label={label('is_active', 'Active')}
                disabled={Boolean(entity?.is_default)}
            />
            <SwitchField
                name="portal_enabled"
                label={label(
                    'portal_enabled',
                    'Enable customer and supplier portal',
                )}
            />
            <LogoField hasExistingLogo={Boolean(entity?.logo_path)} />
        </>
    );
}

function CompanyFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    serverError = null,
}: Readonly<CompanyFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<CompanyFormData, Company>({
        schema: companyFormSchema,
        getDefaults: getCompanyFormDefaults,
        entity,
    });

    return (
        <EntityForm<CompanyFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(`${FP}.${entity ? 'edit_title' : 'add_title'}`)}
            submitLabel={t(entity ? 'common.update' : 'common.add')}
            onSubmit={onSubmit}
            isLoading={isLoading}
            className="sm:max-w-[680px]"
        >
            {serverError ? (
                <Alert variant="destructive" role="alert">
                    <AlertCircleIcon />
                    <AlertTitle>{t(`${FP}.error_title`)}</AlertTitle>
                    <AlertDescription>{serverError}</AlertDescription>
                </Alert>
            ) : null}
            <CompanyFormFields entity={entity} />
        </EntityForm>
    );
}

export const CompanyForm = memo<CompanyFormProps>(function CompanyForm(props) {
    const formKey = useFormOpenCycleKey(
        props.open,
        String(props.entity?.ulid ?? 'create'),
    );

    return <CompanyFormInner key={formKey} {...props} />;
});
