'use client';

import { memo, useEffect } from 'react';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { CompanyBranchFields } from '@/components/webhooks-api/CompanyBranchFields';
import { MultiCheckboxField } from '@/components/webhooks-api/MultiCheckboxField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type {
    WebhookEndpoint,
    WebhookFormData,
    WebhookPayload,
} from '@/types/webhook';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { WEBHOOK_EVENT_VALUES, catalogKey } from '@/utils/webhook-api-catalog';
import { webhookFormSchema } from '@/utils/webhook-api-schemas';

interface WebhookFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: WebhookEndpoint | null;
    onSubmit: (payload: WebhookPayload, companyId: string) => void;
    isLoading?: boolean;
}

function getWebhookFormDefaults(
    entity?: WebhookEndpoint | null,
): WebhookFormData {
    return {
        name: entity?.name ?? '',
        url: entity?.url ?? '',
        company_id: '',
        branch_id: entity?.branch_id ? String(entity.branch_id) : '',
        events: entity?.events ?? [],
        is_active: entity?.is_active ?? true,
    };
}

function WebhookFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<WebhookFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<WebhookFormData, WebhookEndpoint>({
        schema: webhookFormSchema,
        getDefaults: getWebhookFormDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;

    // Reset penuh tiap dialog dibuka.
    useEffect(() => {
        if (open) {
            form.reset(getWebhookFormDefaults(entity));
        }
    }, [open, entity, form]);

    const eventOptions = WEBHOOK_EVENT_VALUES.map((value) => ({
        value,
        label: value,
        description: t(`form_fields.webhooks.event_${catalogKey(value)}`),
    }));

    return (
        <EntityForm<WebhookFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.webhooks.edit_title')
                    : t('form_fields.webhooks.add_title')
            }
            submitLabel={
                isEdit
                    ? t('form_fields.webhooks.submit_edit')
                    : t('form_fields.webhooks.submit_create')
            }
            onSubmit={(data) =>
                onSubmit(
                    {
                        name: data.name.trim(),
                        url: data.url.trim(),
                        branch_id: data.branch_id
                            ? Number(data.branch_id)
                            : null,
                        events: data.events,
                        is_active: data.is_active,
                    },
                    data.company_id,
                )
            }
            isLoading={isLoading}
        >
            {entity?.rotation_grace_active ? (
                <p
                    className="rounded-md border border-info/30 bg-info/10 p-3 text-sm text-info"
                    data-testid="webhook-rotation-banner"
                >
                    {t('page.webhooks.rotation_banner', {
                        until: formatDateTimeByRegionalSettings(
                            entity.previous_secret_expires_at,
                        ),
                    })}
                </p>
            ) : null}
            <InputField
                name="name"
                label={t('form_fields.webhooks.name')}
                placeholder={t('form_fields.webhooks.name_placeholder')}
            />
            <InputField
                name="url"
                label={t('form_fields.webhooks.url')}
                placeholder="https://integrasi.perusahaan.contoh/webhook"
                inputMode="url"
            />
            <CompanyBranchFields
                isEdit={isEdit}
                branchName={entity?.branch?.name}
                entityCompanyId={entity?.company_id}
                i18nPrefix="webhooks"
            />
            <MultiCheckboxField
                name="events"
                label={t('form_fields.webhooks.events')}
                options={eventOptions}
                testId="webhook-events"
            />
            <SwitchField
                name="is_active"
                label={t('form_fields.webhooks.is_active')}
            />
        </EntityForm>
    );
}

export const WebhookForm = memo<WebhookFormProps>(function WebhookForm(props) {
    return <WebhookFormInner {...props} />;
});
