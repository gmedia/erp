'use client';

import { memo, useEffect } from 'react';
import { useFormContext } from 'react-hook-form';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { TextareaField } from '@/components/common/TextareaField';
import { CompanyBranchFields } from '@/components/webhooks-api/CompanyBranchFields';
import { MultiCheckboxField } from '@/components/webhooks-api/MultiCheckboxField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type { ApiKey, ApiKeyFormData, ApiKeyPayload } from '@/types/api-key';
import {
    API_KEY_FIELD_OPTIONS,
    API_KEY_RESOURCE_SCOPES,
    API_KEY_SCOPE_VALUES,
    catalogKey,
} from '@/utils/webhook-api-catalog';
import { apiKeyFormSchema } from '@/utils/webhook-api-schemas';

interface ApiKeyFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ApiKey | null;
    onSubmit: (payload: ApiKeyPayload, companyId: string) => void;
    isLoading?: boolean;
}

const emptyAllowedFields = (): Record<string, string[]> =>
    Object.fromEntries(Object.keys(API_KEY_FIELD_OPTIONS).map((r) => [r, []]));

function getApiKeyFormDefaults(entity?: ApiKey | null): ApiKeyFormData {
    const stored =
        entity?.allowed_fields && !Array.isArray(entity.allowed_fields)
            ? entity.allowed_fields
            : {};

    return {
        name: entity?.name ?? '',
        company_id: '',
        branch_id: entity?.branch_id ? String(entity.branch_id) : '',
        scopes: entity?.scopes ?? [],
        allowed_fields: { ...emptyAllowedFields(), ...stored },
        allowed_ips: (entity?.allowed_ips ?? []).join('\n'),
        rate_limit_per_minute: String(entity?.rate_limit_per_minute ?? 60),
        expires_at: entity?.expires_at ? entity.expires_at.slice(0, 10) : '',
    };
}

function splitIps(raw: string): string[] {
    return raw
        .split(/[\s,]+/)
        .map((value) => value.trim())
        .filter(Boolean);
}

function ApiKeyFormFields({
    isEdit,
    entity,
}: Readonly<{ isEdit: boolean; entity?: ApiKey | null }>) {
    const { t } = useTranslation();
    const form = useFormContext<ApiKeyFormData>();
    const selected = form.watch('scopes');

    const scopeOptions = API_KEY_SCOPE_VALUES.map((value) => ({
        value,
        label: t(`form_fields.api_keys.scope_${catalogKey(value)}`),
    }));

    return (
        <>
            <InputField
                name="name"
                label={t('form_fields.api_keys.name')}
                placeholder={t('form_fields.api_keys.name_placeholder')}
            />
            <CompanyBranchFields
                isEdit={isEdit}
                branchName={entity?.branch?.name}
                entityCompanyId={entity?.company_id}
                i18nPrefix="api_keys"
            />
            <MultiCheckboxField
                name="scopes"
                label={t('form_fields.api_keys.scopes')}
                options={scopeOptions}
                testId="api-key-scopes"
            />
            {Object.entries(API_KEY_RESOURCE_SCOPES)
                .filter(([, scope]) => selected.includes(scope))
                .map(([resource]) => (
                    <MultiCheckboxField
                        key={resource}
                        name={`allowed_fields.${resource}`}
                        label={t('form_fields.api_keys.allowed_fields_for', {
                            resource: t(
                                `form_fields.api_keys.resource_${resource}`,
                            ),
                        })}
                        options={(API_KEY_FIELD_OPTIONS[resource] ?? []).map(
                            (field) => ({
                                value: field,
                                label: field,
                            }),
                        )}
                    />
                ))}
            <TextareaField
                name="allowed_ips"
                label={t('form_fields.api_keys.allowed_ips')}
                placeholder={t('form_fields.api_keys.allowed_ips_placeholder')}
                rows={3}
            />
            <InputField
                name="rate_limit_per_minute"
                label={t('form_fields.api_keys.rate_limit')}
                inputMode="numeric"
            />
            <DatePickerField
                name="expires_at"
                label={t('form_fields.api_keys.expires_at')}
                placeholder={t('form_fields.api_keys.expires_at_placeholder')}
            />
        </>
    );
}

function ApiKeyFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<ApiKeyFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ApiKeyFormData, ApiKey>({
        schema: apiKeyFormSchema,
        getDefaults: getApiKeyFormDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;

    // Reset penuh tiap dialog dibuka: tidak ada sisa input/secret dari sesi sebelumnya.
    useEffect(() => {
        if (open) {
            form.reset(getApiKeyFormDefaults(entity));
        }
    }, [open, entity, form]);

    const handleSubmit = (data: ApiKeyFormData) => {
        const allowedFields = Object.fromEntries(
            Object.entries(API_KEY_RESOURCE_SCOPES)
                .filter(([, scope]) => data.scopes.includes(scope))
                .map(([resource]) => [
                    resource,
                    data.allowed_fields[resource] ?? [],
                ]),
        );
        const originalExpiry = entity?.expires_at?.slice(0, 10) ?? '';
        const expiresUnchanged = isEdit && data.expires_at === originalExpiry;

        onSubmit(
            {
                name: data.name.trim(),
                branch_id: data.branch_id ? Number(data.branch_id) : null,
                scopes: data.scopes,
                allowed_fields: allowedFields,
                allowed_ips: splitIps(data.allowed_ips),
                rate_limit_per_minute: Number(data.rate_limit_per_minute),
                ...(expiresUnchanged
                    ? {}
                    : { expires_at: data.expires_at || null }),
            },
            data.company_id,
        );
    };

    return (
        <EntityForm<ApiKeyFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.api_keys.edit_title')
                    : t('form_fields.api_keys.add_title')
            }
            submitLabel={
                isEdit
                    ? t('form_fields.api_keys.submit_edit')
                    : t('form_fields.api_keys.submit_create')
            }
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <ApiKeyFormFields isEdit={isEdit} entity={entity} />
        </EntityForm>
    );
}

export const ApiKeyForm = memo<ApiKeyFormProps>(function ApiKeyForm(props) {
    return <ApiKeyFormInner {...props} />;
});
