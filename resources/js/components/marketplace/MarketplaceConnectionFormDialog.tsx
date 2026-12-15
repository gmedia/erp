'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';

import {
    configBool,
    credentialFieldsForProvider,
    credentialLabelKey,
    MARKETPLACE_PROVIDERS,
    namedOptionLabel,
    namedOptionValue,
    providerLabelKey,
    type MarketplaceConnection,
    type MarketplaceProvider,
} from './marketplace-helpers';

const connectionFormSchema = z.object({
    name: z.string().trim().min(1).max(255),
    provider: z.enum(MARKETPLACE_PROVIDERS),
    branch_id: z.string().optional(),
    is_active: z.boolean(),
    sync_stock: z.boolean(),
    sync_price: z.boolean(),
    sync_orders: z.boolean(),
    webhook_secret: z.string().max(2000),
    partner_id: z.string().max(2000),
    partner_key: z.string().max(2000),
    shop_id: z.string().max(2000),
    client_id: z.string().max(2000),
    client_secret: z.string().max(2000),
    app_key: z.string().max(2000),
    app_secret: z.string().max(2000),
    access_token: z.string().max(2000),
    shop_cipher: z.string().max(2000),
    api_key: z.string().max(2000),
    api_secret: z.string().max(2000),
});

export type MarketplaceConnectionFormValues = z.infer<
    typeof connectionFormSchema
>;

function getDefaults(
    entity?: MarketplaceConnection | null,
): MarketplaceConnectionFormValues {
    const config = entity?.config ?? null;
    const provider = (entity?.provider ?? 'shopee') as MarketplaceProvider;

    return {
        name: entity?.name ?? '',
        provider,
        branch_id: entity?.branch_id ? String(entity.branch_id) : '',
        is_active: entity?.is_active ?? true,
        sync_stock: configBool(config, 'sync_stock', true),
        sync_price: configBool(config, 'sync_price', true),
        sync_orders: configBool(config, 'sync_orders', true),
        webhook_secret: '',
        partner_id: '',
        partner_key: '',
        shop_id: '',
        client_id: '',
        client_secret: '',
        app_key: '',
        app_secret: '',
        access_token: '',
        shop_cipher: '',
        api_key: '',
        api_secret: '',
    };
}

/**
 * Payload API koneksi: kredensial dan webhook secret write-only; saat ubah,
 * field kosong tidak dikirim agar nilai lama dipertahankan backend.
 */
export function toMarketplaceConnectionPayload(
    values: MarketplaceConnectionFormValues,
    isCreate: boolean,
): Record<string, unknown> {
    const credentials: Record<string, string> = {};

    for (const field of credentialFieldsForProvider(values.provider)) {
        const raw = values[field as keyof MarketplaceConnectionFormValues];

        if (typeof raw === 'string') {
            const trimmed = raw.trim();

            if (trimmed !== '') {
                credentials[field] = trimmed;
            }
        }
    }

    const payload: Record<string, unknown> = {
        provider: values.provider,
        name: values.name.trim(),
        branch_id: values.branch_id ? Number(values.branch_id) : null,
        config: {
            sync_stock: values.sync_stock,
            sync_price: values.sync_price,
            sync_orders: values.sync_orders,
        },
        is_active: values.is_active,
    };

    if (isCreate || Object.keys(credentials).length > 0) {
        payload.credentials = credentials;
    }

    const secret = values.webhook_secret.trim();

    if (secret !== '') {
        payload.webhook_secret = secret;
    }

    return payload;
}

type MarketplaceConnectionFormDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: MarketplaceConnection | null;
    isLoading?: boolean;
    isTesting?: boolean;
    onSubmit: (values: MarketplaceConnectionFormValues) => void;
    onTestConnection?: (entity: MarketplaceConnection) => void;
};

export function MarketplaceConnectionFormDialog({
    open,
    onOpenChange,
    entity,
    isLoading = false,
    isTesting = false,
    onSubmit,
    onTestConnection,
}: Readonly<MarketplaceConnectionFormDialogProps>) {
    const { t } = useTranslation();
    const defaults = useMemo(() => getDefaults(entity), [entity]);
    const form = useForm<MarketplaceConnectionFormValues>({
        resolver: zodResolver(connectionFormSchema),
        defaultValues: defaults,
    });

    useEffect(() => {
        if (open) {
            form.reset(defaults);
        }
    }, [defaults, form, open]);

    const provider = form.watch('provider');
    const isCreate = !entity;
    const credentialFields = credentialFieldsForProvider(provider);

    const providerOptions = MARKETPLACE_PROVIDERS.map((value) => ({
        value,
        label: {
            key: providerLabelKey(value),
            fallback: value,
        },
    }));

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[640px]">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate
                            ? t('page.marketplace_connections.add_title')
                            : t('page.marketplace_connections.edit_title')}
                    </DialogTitle>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3 sm:grid-cols-2"
                        onSubmit={form.handleSubmit(onSubmit)}
                    >
                        <InputField
                            name="name"
                            label={{
                                key: 'page.marketplace_connections.form_name',
                                fallback: 'Connection Name',
                            }}
                            placeholder={{
                                key: 'page.marketplace_connections.form_name_placeholder',
                                fallback: 'e.g. Official Store',
                            }}
                        />
                        <SelectField
                            name="provider"
                            label={{
                                key: 'page.marketplace_connections.form_provider',
                                fallback: 'Provider',
                            }}
                            options={providerOptions}
                        />
                        <AsyncSelectField
                            name="branch_id"
                            label={{
                                key: 'page.marketplace_connections.form_branch',
                                fallback: 'Branch',
                            }}
                            url="/api/branches"
                            initialLabel={entity?.branch?.name}
                            labelFn={namedOptionLabel}
                            valueFn={namedOptionValue}
                        />
                        <SwitchField
                            name="is_active"
                            className="flex items-center justify-between gap-3 rounded-md border p-3"
                            label={{
                                key: 'page.marketplace_connections.form_active',
                                fallback: 'Active',
                            }}
                        />

                        <h3 className="text-sm font-semibold sm:col-span-2">
                            {t(
                                'page.marketplace_connections.form_credentials_section',
                            )}
                        </h3>
                        {credentialFields.map((field) => (
                            <InputField
                                key={field}
                                name={field}
                                type="password"
                                autoComplete="new-password"
                                label={{
                                    key: credentialLabelKey(field),
                                    fallback: field,
                                }}
                            />
                        ))}
                        <InputField
                            name="webhook_secret"
                            type="password"
                            autoComplete="new-password"
                            label={{
                                key: 'page.marketplace_connections.form_webhook_secret',
                                fallback: 'Webhook Secret',
                            }}
                        />

                        {!isCreate && entity?.has_credentials && (
                            <p className="text-sm text-muted-foreground sm:col-span-2">
                                {t(
                                    'page.marketplace_connections.credentials_hint',
                                )}
                            </p>
                        )}

                        <h3 className="text-sm font-semibold sm:col-span-2">
                            {t(
                                'page.marketplace_connections.form_config_section',
                            )}
                        </h3>
                        <SwitchField
                            name="sync_stock"
                            className="flex items-center justify-between gap-3 rounded-md border p-3"
                            label={{
                                key: 'page.marketplace_connections.form_sync_stock',
                                fallback: 'Sync Stock',
                            }}
                        />
                        <SwitchField
                            name="sync_price"
                            className="flex items-center justify-between gap-3 rounded-md border p-3"
                            label={{
                                key: 'page.marketplace_connections.form_sync_price',
                                fallback: 'Sync Price',
                            }}
                        />
                        <SwitchField
                            name="sync_orders"
                            className="flex items-center justify-between gap-3 rounded-md border p-3 sm:col-span-2"
                            label={{
                                key: 'page.marketplace_connections.form_sync_orders',
                                fallback: 'Sync Orders',
                            }}
                        />

                        <DialogFooter className="sm:col-span-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            {!isCreate && entity && onTestConnection && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={isTesting}
                                    onClick={() => onTestConnection(entity)}
                                >
                                    {t(
                                        'page.marketplace_connections.test_connection',
                                    )}
                                </Button>
                            )}
                            <Button type="submit" disabled={isLoading}>
                                {t('common.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}
