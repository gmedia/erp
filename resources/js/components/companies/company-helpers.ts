import { type BadgeVariant } from '@/components/ui/badge';
import {
    type BudgetControlMode,
    type Company,
    type CompanyPayload,
    type ConsolidationMethod,
} from '@/types/company';
import {
    type CompanyFormData,
    type SalesBackorderMode,
} from '@/utils/company-schemas';
import { formatNumberByRegionalSettings } from '@/utils/number-format';

export const COMPANIES_API = '/api/companies';
export const COMPANIES_QUERY_KEY = ['companies'];
export const COMPANY_SUMMARY_QUERY_KEY = ['companies', 'summary'];
/** Purpose chunk upload logo entitas; BUKAN `company_logo` (SVG-only, branding aplikasi). */
export const COMPANY_LOGO_PURPOSE = 'company_entity_logo';
export const COMPANY_SIGNATURE_PURPOSE = 'company_signature';

export const CONSOLIDATION_VARIANT: Record<ConsolidationMethod, BadgeVariant> =
    {
        full: 'success',
        equity: 'info',
        none: 'neutral',
    };

export const BUDGET_CONTROL_VARIANT: Record<BudgetControlMode, BadgeVariant> = {
    off: 'neutral',
    warn: 'warning',
    block: 'destructive-soft',
};

export function companyOptionLabel(item: {
    code: string;
    name: string;
}): string {
    return `${item.code} — ${item.name}`;
}

export function toSalesBackorderMode(
    value?: boolean | null,
): SalesBackorderMode {
    if (value === true) return 'enabled';
    if (value === false) return 'disabled';

    return 'inherit';
}

export function fromSalesBackorderMode(
    mode: SalesBackorderMode,
): boolean | null {
    if (mode === 'enabled') return true;
    if (mode === 'disabled') return false;

    return null;
}

export function getCompanyFormDefaults(
    entity?: Company | null,
): CompanyFormData {
    return {
        code: entity?.code ?? '',
        name: entity?.name ?? '',
        legal_name: entity?.legal_name ?? '',
        tax_id: entity?.tax_id ?? '',
        is_pkp: Boolean(entity?.is_pkp),
        base_currency_id: entity?.base_currency_id
            ? String(entity.base_currency_id)
            : '',
        parent_company_id: entity?.parent_company_id
            ? String(entity.parent_company_id)
            : '',
        ownership_percentage: entity?.ownership_percentage ?? '100',
        consolidation_method: entity?.consolidation_method ?? 'full',
        acquisition_date: entity?.acquisition_date ?? '',
        acquisition_exchange_rate: entity?.acquisition_exchange_rate ?? '',
        is_active: entity?.is_active ?? true,
        portal_enabled: entity?.portal_enabled ?? false,
        budget_control_mode: entity?.budget_control_mode ?? 'off',
        sales_backorder_enabled: toSalesBackorderMode(
            entity?.sales_backorder_enabled,
        ),
        // Logo lama tidak dikirim ulang: token baru hanya bila pengguna mengunggah berkas.
        logo_upload_id: '',
        address: entity?.address ?? '',
        phone: entity?.phone ?? '',
        email: entity?.email ?? '',
        website: entity?.website ?? '',
        pdf_signer_name: entity?.pdf_signer_name ?? '',
        pdf_signer_title: entity?.pdf_signer_title ?? '',
        pdf_signature_upload_id: '',
        clear_pdf_signature: false,
    };
}

const orNull = (value: string): string | null => (value === '' ? null : value);
const idOrNull = (value: string): number | null =>
    value === '' ? null : Number(value);

/** Berkas baru selalu menggantikan yang lama, jadi penghapusan hanya dikirim bila tidak ada unggahan. */
function signaturePayload(
    data: CompanyFormData,
): Pick<CompanyPayload, 'pdf_signature_upload_id' | 'clear_pdf_signature'> {
    if (data.pdf_signature_upload_id !== '') {
        return { pdf_signature_upload_id: data.pdf_signature_upload_id };
    }

    return data.clear_pdf_signature ? { clear_pdf_signature: true } : {};
}

/** Ubah nilai form menjadi payload API; FK tetap ID numerik (bukan ULID). */
export function toCompanyPayload(data: CompanyFormData): CompanyPayload {
    return {
        code: data.code,
        name: data.name,
        legal_name: orNull(data.legal_name),
        tax_id: orNull(data.tax_id),
        is_pkp: data.is_pkp,
        base_currency_id: idOrNull(data.base_currency_id),
        parent_company_id: idOrNull(data.parent_company_id),
        ownership_percentage: data.ownership_percentage,
        consolidation_method: data.consolidation_method,
        acquisition_date: orNull(data.acquisition_date),
        acquisition_exchange_rate: orNull(data.acquisition_exchange_rate),
        is_active: data.is_active,
        portal_enabled: data.portal_enabled,
        budget_control_mode: data.budget_control_mode,
        sales_backorder_enabled: fromSalesBackorderMode(
            data.sales_backorder_enabled,
        ),
        ...(data.logo_upload_id === ''
            ? {}
            : { logo_upload_id: data.logo_upload_id }),
        address: orNull(data.address),
        phone: orNull(data.phone),
        email: orNull(data.email),
        website: orNull(data.website),
        pdf_signer_name: orNull(data.pdf_signer_name),
        pdf_signer_title: orNull(data.pdf_signer_title),
        ...signaturePayload(data),
    };
}

/** Persentase kepemilikan mengikuti format angka regional (selalu 2 desimal). */
export function formatOwnership(value: string): string {
    return `${formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}%`;
}
