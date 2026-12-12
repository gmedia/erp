import { type BadgeVariant } from '@/components/ui/badge';
import {
    type Company,
    type CompanyPayload,
    type ConsolidationMethod,
} from '@/types/company';
import { type CompanyFormData } from '@/utils/company-schemas';
import { formatNumberByRegionalSettings } from '@/utils/number-format';

export const COMPANIES_API = '/api/companies';
export const COMPANIES_QUERY_KEY = ['companies'];
export const COMPANY_SUMMARY_QUERY_KEY = ['companies', 'summary'];
/** Purpose chunk upload logo entitas; BUKAN `company_logo` (SVG-only, branding aplikasi). */
export const COMPANY_LOGO_PURPOSE = 'company_entity_logo';

export const CONSOLIDATION_VARIANT: Record<ConsolidationMethod, BadgeVariant> =
    {
        full: 'success',
        equity: 'info',
        none: 'neutral',
    };

export function companyOptionLabel(item: {
    code: string;
    name: string;
}): string {
    return `${item.code} — ${item.name}`;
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
        // Logo lama tidak dikirim ulang: token baru hanya bila pengguna mengunggah berkas.
        logo_upload_id: '',
    };
}

const orNull = (value: string): string | null => (value === '' ? null : value);
const idOrNull = (value: string): number | null =>
    value === '' ? null : Number(value);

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
        ...(data.logo_upload_id === ''
            ? {}
            : { logo_upload_id: data.logo_upload_id }),
    };
}

/** Persentase kepemilikan mengikuti format angka regional (selalu 2 desimal). */
export function formatOwnership(value: string): string {
    return `${formatNumberByRegionalSettings(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}%`;
}
