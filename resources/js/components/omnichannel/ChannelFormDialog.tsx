'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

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
    configString,
    OMNICHANNEL_CHANNEL_TYPES,
    OMNICHANNEL_EMAIL_PROVIDERS,
    type OmnichannelChannel,
} from './omnichannel-helpers';

const channelFormSchema = z.object({
    name: z.string().trim().min(1).max(255),
    channel_type: z.enum(['whatsapp', 'email']),
    is_active: z.boolean(),
    phone_number_id: z.string().max(255),
    access_token: z.string().max(2000),
    app_secret: z.string().max(2000),
    verify_token: z.string().max(2000),
    api_version: z.string().max(50),
    provider: z.enum(['smtp', 'imap']),
    from_address: z.string().max(255),
    from_name: z.string().max(255),
    default_subject: z.string().max(255),
    webhook_secret: z.string().max(2000),
    smtp_host: z.string().max(255),
    smtp_username: z.string().max(255),
    smtp_password: z.string().max(2000),
    imap_host: z.string().max(255),
    imap_username: z.string().max(255),
    imap_password: z.string().max(2000),
});

export type ChannelFormValues = z.infer<typeof channelFormSchema>;

function getDefaults(entity?: OmnichannelChannel | null): ChannelFormValues {
    const config = entity?.config ?? null;

    return {
        name: entity?.name ?? '',
        channel_type: entity?.channel_type ?? 'whatsapp',
        is_active: entity?.is_active ?? true,
        phone_number_id: configString(config, 'phone_number_id'),
        access_token: '',
        app_secret: '',
        verify_token: '',
        api_version: configString(config, 'api_version') || 'v20.0',
        provider: configString(config, 'provider') === 'imap' ? 'imap' : 'smtp',
        from_address: configString(config, 'from_address'),
        from_name: configString(config, 'from_name'),
        default_subject: configString(config, 'default_subject'),
        webhook_secret: '',
        smtp_host: '',
        smtp_username: '',
        smtp_password: '',
        imap_host: '',
        imap_username: '',
        imap_password: '',
    };
}

/**
 * Payload API kanal: field non-sensitif masuk `config`, field sensitif masuk
 * `credentials`. Saat ubah, `credentials` kosong tidak dikirim agar nilai lama
 * dipertahankan backend (write-only, kosong = tidak berubah).
 */
export function toChannelPayload(
    values: ChannelFormValues,
    isCreate: boolean,
): Record<string, unknown> {
    const config: Record<string, string> = {};
    const credentials: Record<string, string> = {};

    const assignFilled = (
        target: Record<string, string>,
        key: string,
        value: string,
    ) => {
        const trimmed = value.trim();
        if (trimmed !== '') {
            target[key] = trimmed;
        }
    };

    if (values.channel_type === 'whatsapp') {
        assignFilled(config, 'phone_number_id', values.phone_number_id);
        assignFilled(config, 'api_version', values.api_version);
        assignFilled(credentials, 'access_token', values.access_token);
        assignFilled(credentials, 'app_secret', values.app_secret);
        assignFilled(credentials, 'verify_token', values.verify_token);
    } else {
        config.provider = values.provider;
        assignFilled(config, 'from_address', values.from_address);
        assignFilled(config, 'from_name', values.from_name);
        assignFilled(config, 'default_subject', values.default_subject);
        assignFilled(credentials, 'webhook_secret', values.webhook_secret);

        if (values.provider === 'smtp') {
            assignFilled(credentials, 'smtp_host', values.smtp_host);
            assignFilled(credentials, 'smtp_username', values.smtp_username);
            assignFilled(credentials, 'smtp_password', values.smtp_password);
        } else {
            assignFilled(credentials, 'imap_host', values.imap_host);
            assignFilled(credentials, 'imap_username', values.imap_username);
            assignFilled(credentials, 'imap_password', values.imap_password);
        }
    }

    const payload: Record<string, unknown> = {
        name: values.name.trim(),
        channel_type: values.channel_type,
        is_active: values.is_active,
        config,
    };

    if (isCreate || Object.keys(credentials).length > 0) {
        payload.credentials = credentials;
    }

    return payload;
}

type ChannelFormDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: OmnichannelChannel | null;
    isLoading?: boolean;
    isTesting?: boolean;
    onSubmit: (values: ChannelFormValues) => void;
    onTestConnection?: (entity: OmnichannelChannel) => void;
};

export function ChannelFormDialog({
    open,
    onOpenChange,
    entity,
    isLoading = false,
    isTesting = false,
    onSubmit,
    onTestConnection,
}: Readonly<ChannelFormDialogProps>) {
    const { t } = useTranslation();
    const defaults = useMemo(() => getDefaults(entity), [entity]);
    const form = useForm<ChannelFormValues>({
        resolver: zodResolver(channelFormSchema),
        defaultValues: defaults,
    });

    useEffect(() => {
        if (open) {
            form.reset(defaults);
        }
    }, [defaults, form, open]);

    const channelType = form.watch('channel_type');
    const provider = form.watch('provider');
    const isCreate = !entity;
    const hasStoredCredentials = Boolean(entity?.has_credentials);

    const channelTypeOptions = OMNICHANNEL_CHANNEL_TYPES.map((type) => ({
        value: type,
        label: t(`page.omnichannel_channels.type_${type}`),
    }));

    const providerOptions = OMNICHANNEL_EMAIL_PROVIDERS.map((value) => ({
        value,
        label: t(`page.omnichannel_channels.provider_${value}`),
    }));

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-[640px]">
                <DialogHeader>
                    <DialogTitle>
                        {isCreate
                            ? t('page.omnichannel_channels.add_title')
                            : t('page.omnichannel_channels.edit_title')}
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
                                key: 'page.omnichannel_channels.form_name',
                                fallback: 'Channel Name',
                            }}
                            placeholder={{
                                key: 'page.omnichannel_channels.form_name_placeholder',
                                fallback: 'e.g. Sales WhatsApp',
                            }}
                        />
                        <SelectField
                            name="channel_type"
                            label={{
                                key: 'page.omnichannel_channels.form_type',
                                fallback: 'Channel Type',
                            }}
                            options={channelTypeOptions}
                        />
                        <SwitchField
                            name="is_active"
                            className="flex items-center justify-between gap-3 rounded-md border p-3 sm:col-span-2"
                            label={{
                                key: 'page.omnichannel_channels.form_active',
                                fallback: 'Active',
                            }}
                        />

                        {channelType === 'whatsapp' ? (
                            <>
                                <h3 className="text-sm font-semibold sm:col-span-2">
                                    {t(
                                        'page.omnichannel_channels.form_whatsapp_section',
                                    )}
                                </h3>
                                <InputField
                                    name="phone_number_id"
                                    label={{
                                        key: 'page.omnichannel_channels.form_phone_number_id',
                                        fallback: 'Phone Number ID',
                                    }}
                                />
                                <InputField
                                    name="api_version"
                                    label={{
                                        key: 'page.omnichannel_channels.form_api_version',
                                        fallback: 'API Version',
                                    }}
                                />
                                <InputField
                                    name="access_token"
                                    type="password"
                                    autoComplete="new-password"
                                    label={{
                                        key: 'page.omnichannel_channels.form_access_token',
                                        fallback: 'Access Token',
                                    }}
                                />
                                <InputField
                                    name="app_secret"
                                    type="password"
                                    autoComplete="new-password"
                                    label={{
                                        key: 'page.omnichannel_channels.form_app_secret',
                                        fallback: 'App Secret',
                                    }}
                                />
                                <InputField
                                    name="verify_token"
                                    type="password"
                                    autoComplete="new-password"
                                    label={{
                                        key: 'page.omnichannel_channels.form_verify_token',
                                        fallback: 'Verify Token',
                                    }}
                                />
                            </>
                        ) : (
                            <>
                                <h3 className="text-sm font-semibold sm:col-span-2">
                                    {t(
                                        'page.omnichannel_channels.form_email_section',
                                    )}
                                </h3>
                                <SelectField
                                    name="provider"
                                    label={{
                                        key: 'page.omnichannel_channels.form_provider',
                                        fallback: 'Provider',
                                    }}
                                    options={providerOptions}
                                />
                                <InputField
                                    name="from_address"
                                    type="email"
                                    label={{
                                        key: 'page.omnichannel_channels.form_from_address',
                                        fallback: 'From Address',
                                    }}
                                />
                                <InputField
                                    name="from_name"
                                    label={{
                                        key: 'page.omnichannel_channels.form_from_name',
                                        fallback: 'From Name',
                                    }}
                                />
                                <InputField
                                    name="default_subject"
                                    label={{
                                        key: 'page.omnichannel_channels.form_default_subject',
                                        fallback: 'Default Subject',
                                    }}
                                />
                                <InputField
                                    name="webhook_secret"
                                    type="password"
                                    autoComplete="new-password"
                                    label={{
                                        key: 'page.omnichannel_channels.form_webhook_secret',
                                        fallback: 'Webhook Secret',
                                    }}
                                />
                                {provider === 'smtp' ? (
                                    <>
                                        <InputField
                                            name="smtp_host"
                                            label={{
                                                key: 'page.omnichannel_channels.form_smtp_host',
                                                fallback: 'SMTP Host',
                                            }}
                                        />
                                        <InputField
                                            name="smtp_username"
                                            label={{
                                                key: 'page.omnichannel_channels.form_smtp_username',
                                                fallback: 'SMTP Username',
                                            }}
                                        />
                                        <InputField
                                            name="smtp_password"
                                            type="password"
                                            autoComplete="new-password"
                                            label={{
                                                key: 'page.omnichannel_channels.form_smtp_password',
                                                fallback: 'SMTP Password',
                                            }}
                                        />
                                    </>
                                ) : (
                                    <>
                                        <InputField
                                            name="imap_host"
                                            label={{
                                                key: 'page.omnichannel_channels.form_imap_host',
                                                fallback: 'IMAP Host',
                                            }}
                                        />
                                        <InputField
                                            name="imap_username"
                                            label={{
                                                key: 'page.omnichannel_channels.form_imap_username',
                                                fallback: 'IMAP Username',
                                            }}
                                        />
                                        <InputField
                                            name="imap_password"
                                            type="password"
                                            autoComplete="new-password"
                                            label={{
                                                key: 'page.omnichannel_channels.form_imap_password',
                                                fallback: 'IMAP Password',
                                            }}
                                        />
                                    </>
                                )}
                            </>
                        )}

                        {hasStoredCredentials && (
                            <p className="text-sm text-muted-foreground sm:col-span-2">
                                {t(
                                    'page.omnichannel_channels.credentials_hint',
                                )}
                            </p>
                        )}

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
                                        'page.omnichannel_channels.test_connection',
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
