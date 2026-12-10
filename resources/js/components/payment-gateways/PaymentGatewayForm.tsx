'use client';

import { memo, useEffect } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { Checkbox } from '@/components/ui/checkbox';
import { FormField } from '@/components/ui/form';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import type {
    PaymentGatewayChannelMap,
    PaymentGatewayChannelSettings,
    PaymentGatewayConfig,
    PaymentGatewayCredentialField,
    PaymentGatewayDriverCatalog,
    PaymentGatewayFormData,
    PaymentGatewayPayload,
} from '@/types/payment-gateway';
import { paymentGatewayFormSchema } from '@/utils/payment-gateway-schemas';

interface PaymentGatewayFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: PaymentGatewayConfig | null;
    catalog: PaymentGatewayDriverCatalog[];
    onSubmit: (payload: PaymentGatewayPayload) => void;
    isLoading?: boolean;
}

interface AccountOption extends Record<string, unknown> {
    id: number;
    code?: string;
    name?: string;
}

const channelKey = (category: string, code: string) => `${category}:${code}`;

function channelSettings(
    value: boolean | PaymentGatewayChannelSettings | undefined,
): PaymentGatewayChannelSettings | null {
    if (value === undefined || value === false) return null;
    if (value === true) return {};

    return value.is_active === false ? null : value;
}

function getDefaults(
    entity?: PaymentGatewayConfig | null,
): PaymentGatewayFormData {
    const enabled: string[] = [];
    const flatFees: Record<string, string> = {};
    const percentFees: Record<string, string> = {};

    for (const [category, codes] of Object.entries(
        entity?.supported_channels ?? {},
    )) {
        const entries = Array.isArray(codes)
            ? Object.fromEntries(
                  (codes as string[]).map((code) => [code, true]),
              )
            : codes;
        for (const [code, raw] of Object.entries(entries)) {
            const settings = channelSettings(raw);
            if (settings === null) continue;
            const key = channelKey(category, code);
            enabled.push(key);
            flatFees[key] = settings.flat_fee ?? '';
            percentFees[key] = settings.percent_fee ?? '';
        }
    }

    return {
        driver: entity?.driver ?? '',
        display_label: entity?.display_label ?? '',
        is_active: entity?.is_active ?? false,
        is_sandbox: entity?.is_sandbox ?? true,
        fee_bearing_mode: entity?.fee_bearing_mode ?? 'merchant',
        credentials: {},
        webhook_secret: '',
        enabled_channels: enabled,
        flat_fees: flatFees,
        percent_fees: percentFees,
        clearing_account_id: entity?.clearing_account_id
            ? String(entity.clearing_account_id)
            : '',
        settlement_bank_account_id: entity?.settlement_bank_account_id
            ? String(entity.settlement_bank_account_id)
            : '',
        fee_expense_account_id: entity?.fee_expense_account_id
            ? String(entity.fee_expense_account_id)
            : '',
    };
}

function accountLabel(item: AccountOption): string {
    return `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim();
}

function CredentialInputs({
    fields,
    savedKeys,
}: Readonly<{
    fields: PaymentGatewayCredentialField[];
    savedKeys: string[];
}>) {
    const { t } = useTranslation();

    return (
        <>
            {fields.map((field) => (
                <InputField
                    key={field.key}
                    name={`credentials.${field.key}`}
                    label={t(`form_fields.payment_gateways.cred_${field.key}`)}
                    type={field.kind === 'secret' ? 'password' : 'text'}
                    autoComplete="off"
                    placeholder={
                        savedKeys.includes(field.key)
                            ? t(
                                  'form_fields.payment_gateways.credential_saved_hint',
                              )
                            : ''
                    }
                    data-testid={`credential-${field.key}`}
                />
            ))}
        </>
    );
}

function ChannelPicker({
    channels,
}: Readonly<{ channels: Record<string, string[]> }>) {
    const { t } = useTranslation();
    const form = useFormContext<PaymentGatewayFormData>();
    const feeMode = form.watch('fee_bearing_mode');
    const enabled = form.watch('enabled_channels');

    return (
        <div className="space-y-3" data-testid="payment-gateway-channels">
            <Label>{t('form_fields.payment_gateways.channels')}</Label>
            {Object.entries(channels).map(([category, codes]) => (
                <div key={category} className="space-y-2 rounded-md border p-3">
                    <p className="text-sm font-medium">
                        {t(`form_fields.payment_gateways.category_${category}`)}
                    </p>
                    {codes.map((code) => {
                        const key = channelKey(category, code);
                        const checked = enabled.includes(key);

                        return (
                            <div
                                key={key}
                                className="flex flex-wrap items-center gap-3"
                            >
                                <div className="flex min-w-32 items-center gap-2">
                                    <Checkbox
                                        id={`channel-${key}`}
                                        checked={checked}
                                        onCheckedChange={(next) =>
                                            form.setValue(
                                                'enabled_channels',
                                                next === true
                                                    ? [...enabled, key]
                                                    : enabled.filter(
                                                          (item) =>
                                                              item !== key,
                                                      ),
                                                { shouldDirty: true },
                                            )
                                        }
                                    />
                                    <Label htmlFor={`channel-${key}`}>
                                        {code}
                                    </Label>
                                </div>
                                {checked && feeMode === 'customer' ? (
                                    <>
                                        <FeeInput
                                            name="flat_fees"
                                            channel={key}
                                            label={t(
                                                'form_fields.payment_gateways.flat_fee',
                                            )}
                                        />
                                        <FeeInput
                                            name="percent_fees"
                                            channel={key}
                                            label={t(
                                                'form_fields.payment_gateways.percent_fee',
                                            )}
                                        />
                                    </>
                                ) : null}
                            </div>
                        );
                    })}
                </div>
            ))}
        </div>
    );
}

function FeeInput({
    name,
    channel,
    label,
}: Readonly<{
    name: 'flat_fees' | 'percent_fees';
    channel: string;
    label: string;
}>) {
    return (
        <FormField
            name={`${name}.${channel}`}
            render={({ field }) => (
                <Input
                    {...field}
                    value={String(field.value ?? '')}
                    inputMode="decimal"
                    aria-label={`${label} ${channel}`}
                    placeholder={label}
                    className="w-40"
                />
            )}
        />
    );
}

function buildChannels(
    data: PaymentGatewayFormData,
    catalog: Record<string, string[]>,
): PaymentGatewayChannelMap {
    const result: PaymentGatewayChannelMap = {};
    const customer = data.fee_bearing_mode === 'customer';

    for (const [category, codes] of Object.entries(catalog)) {
        for (const code of codes) {
            const key = channelKey(category, code);
            if (!data.enabled_channels.includes(key)) continue;

            const flat = customer ? (data.flat_fees[key] ?? '').trim() : '';
            const percent = customer
                ? (data.percent_fees[key] ?? '').trim()
                : '';
            result[category] ??= {};
            result[category][code] =
                flat === '' && percent === ''
                    ? true
                    : {
                          is_active: true,
                          ...(flat === '' ? {} : { flat_fee: flat }),
                          ...(percent === '' ? {} : { percent_fee: percent }),
                      };
        }
    }

    return result;
}

function buildCredentials(
    data: PaymentGatewayFormData,
    fields: PaymentGatewayCredentialField[],
): PaymentGatewayPayload['credentials'] {
    const credentials: PaymentGatewayPayload['credentials'] = {};

    for (const field of fields) {
        const value = (data.credentials[field.key] ?? '').trim();
        if (value === '') continue;
        credentials[field.key] =
            field.kind === 'cidrs'
                ? value.split(/[\s,]+/).filter(Boolean)
                : value;
    }

    return credentials;
}

function PaymentGatewayFormFields({
    isEdit,
    entity,
    catalog,
}: Readonly<{
    isEdit: boolean;
    entity?: PaymentGatewayConfig | null;
    catalog: PaymentGatewayDriverCatalog[];
}>) {
    const { t } = useTranslation();
    const form = useFormContext<PaymentGatewayFormData>();
    const driver = form.watch('driver');
    const driverCatalog = catalog.find((item) => item.key === driver);

    return (
        <>
            <SelectField
                name="driver"
                label={t('form_fields.payment_gateways.driver')}
                placeholder={t(
                    'form_fields.payment_gateways.driver_placeholder',
                )}
                disabled={isEdit}
                options={catalog.map((item) => ({
                    value: item.key,
                    label: item.key.toUpperCase(),
                }))}
            />
            <InputField
                name="display_label"
                label={t('form_fields.payment_gateways.display_label')}
                placeholder={t(
                    'form_fields.payment_gateways.display_label_placeholder',
                )}
            />
            <SwitchField
                name="is_active"
                label={t('form_fields.payment_gateways.is_active')}
            />
            <SwitchField
                name="is_sandbox"
                label={t('form_fields.payment_gateways.is_sandbox')}
            />
            <SelectField
                name="fee_bearing_mode"
                label={t('form_fields.payment_gateways.fee_bearing_mode')}
                options={[
                    {
                        value: 'merchant',
                        label: t('form_fields.payment_gateways.fee_merchant'),
                    },
                    {
                        value: 'customer',
                        label: t('form_fields.payment_gateways.fee_customer'),
                    },
                ]}
            />
            {driverCatalog ? (
                <>
                    <p className="text-sm font-medium">
                        {t('form_fields.payment_gateways.credentials_title')}
                    </p>
                    <CredentialInputs
                        fields={driverCatalog.credential_fields}
                        savedKeys={entity?.configured_credential_keys ?? []}
                    />
                    <InputField
                        name="webhook_secret"
                        label={t('form_fields.payment_gateways.webhook_secret')}
                        type="password"
                        autoComplete="off"
                        placeholder={
                            entity?.has_webhook_secret
                                ? t(
                                      'form_fields.payment_gateways.credential_saved_hint',
                                  )
                                : ''
                        }
                        data-testid="credential-webhook_secret"
                    />
                    <ChannelPicker channels={driverCatalog.channels} />
                </>
            ) : null}
            {isEdit && entity ? (
                <div className="space-y-2">
                    <Label htmlFor="payment-gateway-webhook-url">
                        {t('form_fields.payment_gateways.webhook_url')}
                    </Label>
                    <Input
                        id="payment-gateway-webhook-url"
                        readOnly
                        value={entity.webhook_url}
                        data-testid="payment-gateway-webhook-url"
                    />
                    <p className="text-xs text-muted-foreground">
                        {t('form_fields.payment_gateways.webhook_url_hint')}
                    </p>
                </div>
            ) : null}
            <AccountField
                name="clearing_account_id"
                label={t('form_fields.payment_gateways.clearing_account')}
                initialLabel={accountText(entity?.clearing_account)}
            />
            <AccountField
                name="settlement_bank_account_id"
                label={t(
                    'form_fields.payment_gateways.settlement_bank_account',
                )}
                initialLabel={accountText(entity?.settlement_bank_account)}
            />
            <AccountField
                name="fee_expense_account_id"
                label={t('form_fields.payment_gateways.fee_expense_account')}
                initialLabel={accountText(entity?.fee_expense_account)}
            />
        </>
    );
}

function accountText(
    account?: { code: string; name: string } | null,
): string | undefined {
    return account ? `${account.code} ${account.name}` : undefined;
}

function AccountField({
    name,
    label,
    initialLabel,
}: Readonly<{ name: string; label: string; initialLabel?: string }>) {
    const { t } = useTranslation();

    return (
        <AsyncSelectField<AccountOption>
            name={name}
            label={label}
            url="/api/accounts?is_active=1&has_children=0"
            placeholder={t('form_fields.payment_gateways.account_placeholder')}
            labelFn={accountLabel}
            initialLabel={initialLabel}
        />
    );
}

function PaymentGatewayFormInner({
    open,
    onOpenChange,
    entity,
    catalog,
    onSubmit,
    isLoading = false,
}: Readonly<PaymentGatewayFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<PaymentGatewayFormData, PaymentGatewayConfig>({
        schema: paymentGatewayFormSchema,
        getDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;

    // Reset penuh tiap dialog dibuka: tidak ada sisa input rahasia dari sesi sebelumnya.
    useEffect(() => {
        if (open) {
            form.reset(getDefaults(entity));
        }
    }, [open, entity, form]);

    const handleSubmit = (data: PaymentGatewayFormData) => {
        const driverCatalog = catalog.find((item) => item.key === data.driver);
        const secret = data.webhook_secret.trim();

        onSubmit({
            ...(isEdit ? {} : { driver: data.driver }),
            display_label: data.display_label.trim(),
            is_active: data.is_active,
            is_sandbox: data.is_sandbox,
            fee_bearing_mode: data.fee_bearing_mode,
            credentials: buildCredentials(
                data,
                driverCatalog?.credential_fields ?? [],
            ),
            ...(secret === '' ? {} : { webhook_secret: secret }),
            supported_channels: buildChannels(
                data,
                driverCatalog?.channels ?? {},
            ),
            clearing_account_id: Number(data.clearing_account_id),
            settlement_bank_account_id: Number(data.settlement_bank_account_id),
            fee_expense_account_id: Number(data.fee_expense_account_id),
        });
    };

    return (
        <EntityForm<PaymentGatewayFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.payment_gateways.edit_title')
                    : t('form_fields.payment_gateways.add_title')
            }
            submitLabel={
                isEdit
                    ? t('form_fields.payment_gateways.submit_edit')
                    : t('form_fields.payment_gateways.submit_create')
            }
            onSubmit={handleSubmit}
            isLoading={isLoading}
            className="max-h-dvh overflow-y-auto sm:max-w-2xl"
        >
            <PaymentGatewayFormFields
                isEdit={isEdit}
                entity={entity}
                catalog={catalog}
            />
        </EntityForm>
    );
}

export const PaymentGatewayForm = memo<PaymentGatewayFormProps>(
    function PaymentGatewayForm(props) {
        return <PaymentGatewayFormInner {...props} />;
    },
);
