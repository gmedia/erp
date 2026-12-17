'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useQuery } from '@tanstack/react-query';
import { useEffect } from 'react';
import { useForm } from 'react-hook-form';
import * as z from 'zod';

import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Form } from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';

export interface SnapBiConnection {
    id: number;
    ulid: string;
    bank_account_id: number;
    name: string;
    environment: 'sandbox' | 'production';
    base_url: string;
    account_no: string;
    partner_id: string;
    channel_id: string;
    client_id: string;
    inbound_signature_mode: 'asymmetric_rsa' | 'symmetric_hmac';
    allowed_webhook_cidrs: string[] | null;
    is_active: boolean;
    has_client_secret: boolean;
    has_private_key: boolean;
    has_bank_public_key: boolean;
    has_webhook_secret: boolean;
    last_synced_at: string | null;
}

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

const connectionSchema = z.object({
    name: z.string().trim().min(1).max(120),
    bank_account_id: z.string().min(1),
    environment: z.enum(['sandbox', 'production']),
    base_url: z.string().trim().min(1).max(500),
    account_no: z.string().trim().min(1).max(64),
    partner_id: z.string().trim().min(1).max(64),
    channel_id: z.string().trim().max(32),
    client_id: z.string().trim().min(1).max(128),
    client_secret: z.string().max(4096),
    private_key_pem: z.string().max(20000),
    bank_public_key_pem: z.string().max(20000),
    inbound_signature_mode: z.enum(['asymmetric_rsa', 'symmetric_hmac']),
    webhook_secret: z.string().max(4096),
    allowed_webhook_cidrs: z.string().max(1000),
    is_active: z.boolean(),
});

export type SnapBiConnectionFormValues = z.infer<typeof connectionSchema>;

const TEXT_FIELDS = [
    {
        name: 'base_url',
        label: 'snap_bi.ui.form_base_url',
        testId: 'snap-bi-base-url',
    },
    {
        name: 'account_no',
        label: 'snap_bi.ui.form_account_no',
        testId: 'snap-bi-account-no',
    },
    {
        name: 'partner_id',
        label: 'snap_bi.ui.form_partner_id',
        testId: 'snap-bi-partner-id',
    },
    {
        name: 'channel_id',
        label: 'snap_bi.ui.form_channel_id',
        testId: 'snap-bi-channel-id',
    },
    {
        name: 'client_id',
        label: 'snap_bi.ui.form_client_id',
        testId: 'snap-bi-client-id',
    },
] as const;

const SECRET_FIELDS = [
    {
        name: 'client_secret',
        label: 'snap_bi.ui.form_client_secret',
        testId: 'snap-bi-client-secret',
        saved: 'has_client_secret',
    },
    {
        name: 'webhook_secret',
        label: 'snap_bi.ui.form_webhook_secret',
        testId: 'snap-bi-webhook-secret',
        saved: 'has_webhook_secret',
    },
] as const;

const SAVED_BADGES = [
    {
        saved: 'has_client_secret',
        label: 'snap_bi.ui.has_client_secret',
        testId: 'snap-bi-has-client-secret',
    },
    {
        saved: 'has_private_key',
        label: 'snap_bi.ui.has_private_key',
        testId: 'snap-bi-has-private-key',
    },
    {
        saved: 'has_webhook_secret',
        label: 'snap_bi.ui.has_webhook_secret',
        testId: 'snap-bi-has-webhook-secret',
    },
    {
        saved: 'has_bank_public_key',
        label: 'snap_bi.ui.has_bank_public_key',
        testId: 'snap-bi-has-bank-public-key',
    },
] as const;

function getDefaults(
    entity?: SnapBiConnection | null,
): SnapBiConnectionFormValues {
    return {
        name: entity?.name ?? '',
        bank_account_id: entity?.bank_account_id
            ? String(entity.bank_account_id)
            : '',
        environment: entity?.environment ?? 'sandbox',
        base_url: entity?.base_url ?? 'https://',
        account_no: entity?.account_no ?? '',
        partner_id: entity?.partner_id ?? '',
        channel_id: entity?.channel_id ?? '95221',
        client_id: entity?.client_id ?? '',
        client_secret: '',
        private_key_pem: '',
        bank_public_key_pem: '',
        inbound_signature_mode:
            entity?.inbound_signature_mode ?? 'symmetric_hmac',
        webhook_secret: '',
        allowed_webhook_cidrs: (entity?.allowed_webhook_cidrs ?? []).join(', '),
        is_active: entity?.is_active ?? true,
    };
}

/** Rahasia write-only; saat ubah field kosong tidak dikirim agar nilai lama dipertahankan. */
export function toSnapBiConnectionPayload(
    values: SnapBiConnectionFormValues,
    isEdit: boolean,
): Record<string, unknown> {
    const payload: Record<string, unknown> = {
        name: values.name.trim(),
        bank_account_id: Number(values.bank_account_id),
        environment: values.environment,
        base_url: values.base_url.trim(),
        account_no: values.account_no.trim(),
        partner_id: values.partner_id.trim(),
        channel_id: values.channel_id.trim(),
        client_id: values.client_id.trim(),
        inbound_signature_mode: values.inbound_signature_mode,
        allowed_webhook_cidrs: values.allowed_webhook_cidrs
            .split(/[\s,]+/)
            .filter(Boolean),
        is_active: values.is_active,
    };
    const clientSecret = values.client_secret.trim();
    const privateKey = values.private_key_pem.trim();
    const bankPublicKey = values.bank_public_key_pem.trim();
    const webhookSecret = values.webhook_secret.trim();

    if (!isEdit || clientSecret !== '') payload.client_secret = clientSecret;
    if (!isEdit || privateKey !== '') payload.private_key_pem = privateKey;
    if (bankPublicKey !== '') payload.bank_public_key_pem = bankPublicKey;
    if (webhookSecret !== '') payload.webhook_secret = webhookSecret;

    return payload;
}

interface SnapBiConnectionDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: SnapBiConnection | null;
    isLoading?: boolean;
    onSubmit: (payload: Record<string, unknown>) => void;
}

export function SnapBiConnectionDialog({
    open,
    onOpenChange,
    entity,
    isLoading = false,
    onSubmit,
}: Readonly<SnapBiConnectionDialogProps>) {
    const { t } = useTranslation();
    const form = useForm<SnapBiConnectionFormValues>({
        resolver: zodResolver(connectionSchema),
        defaultValues: getDefaults(entity),
    });
    const isEdit = entity !== null && entity !== undefined;
    const accountsQuery = useQuery({
        queryKey: ['snap-bi-accounts'],
        enabled: open,
        queryFn: async () => {
            const { data } = await axios.get('/api/accounts', {
                params: { is_active: 1, has_children: 0, per_page: 100 },
            });

            return ((data as { data?: AccountOption[] }).data ??
                []) as AccountOption[];
        },
    });

    useEffect(() => {
        if (open) form.reset(getDefaults(entity));
    }, [entity, form, open]);

    const accountOptions = (accountsQuery.data ?? []).map((account) => ({
        value: String(account.id),
        label: `${account.code} ${account.name}`.trim(),
    }));

    const submit = form.handleSubmit((values) => {
        if (!isEdit) {
            const missingSecret = values.client_secret.trim() === '';
            const missingKey = values.private_key_pem.trim() === '';

            if (missingSecret) {
                form.setError('client_secret', {
                    type: 'manual',
                    message: t('snap_bi.ui.required'),
                });
            }
            if (missingKey) {
                form.setError('private_key_pem', {
                    type: 'manual',
                    message: t('snap_bi.ui.required'),
                });
            }
            if (missingSecret || missingKey) return;
        }

        onSubmit(toSnapBiConnectionPayload(values, isEdit));
    });

    const keptHint = (saved: boolean | undefined) =>
        isEdit && saved ? t('snap_bi.ui.secret_kept_hint') : undefined;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                mobileFullscreen
                className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl"
            >
                <DialogHeader>
                    <DialogTitle>
                        {isEdit
                            ? t('snap_bi.ui.edit_connection')
                            : t('snap_bi.ui.add_connection')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('snap_bi.ui.description')}
                    </DialogDescription>
                </DialogHeader>
                <Form {...form}>
                    <form
                        className="grid gap-3 sm:grid-cols-2"
                        onSubmit={submit}
                        data-testid="snap-bi-connection-form"
                    >
                        <InputField
                            name="name"
                            label={t('snap_bi.ui.form_name')}
                            placeholder={t('snap_bi.ui.form_name_placeholder')}
                            data-testid="snap-bi-name"
                        />
                        <SelectField
                            name="bank_account_id"
                            label={t('snap_bi.ui.form_bank_account')}
                            placeholder={t(
                                'snap_bi.ui.form_bank_account_placeholder',
                            )}
                            options={accountOptions}
                        />
                        <SelectField
                            name="environment"
                            label={t('snap_bi.ui.form_environment')}
                            options={[
                                {
                                    value: 'sandbox',
                                    label: t('snap_bi.ui.sandbox'),
                                },
                                {
                                    value: 'production',
                                    label: t('snap_bi.ui.production'),
                                },
                            ]}
                        />
                        <SelectField
                            name="inbound_signature_mode"
                            label={t('snap_bi.ui.form_inbound_mode')}
                            options={[
                                {
                                    value: 'symmetric_hmac',
                                    label: t('snap_bi.ui.mode_symmetric_hmac'),
                                },
                                {
                                    value: 'asymmetric_rsa',
                                    label: t('snap_bi.ui.mode_asymmetric_rsa'),
                                },
                            ]}
                        />
                        {TEXT_FIELDS.map((field) => (
                            <InputField
                                key={field.name}
                                name={field.name}
                                label={t(field.label)}
                                data-testid={field.testId}
                            />
                        ))}
                        {SECRET_FIELDS.map((field) => (
                            <InputField
                                key={field.name}
                                name={field.name}
                                label={t(field.label)}
                                type="password"
                                autoComplete="new-password"
                                placeholder={keptHint(entity?.[field.saved])}
                                data-testid={field.testId}
                            />
                        ))}
                        {isEdit && entity ? (
                            <div
                                className="space-y-2 rounded-md bg-secondary p-3 sm:col-span-2"
                                data-testid="snap-bi-secret-indicators"
                            >
                                <p className="text-sm font-semibold">
                                    {t('snap_bi.ui.secrets_title')}
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    {SAVED_BADGES.map((badge) => (
                                        <Badge
                                            key={badge.testId}
                                            variant={
                                                entity[badge.saved]
                                                    ? 'success'
                                                    : 'outline'
                                            }
                                            data-testid={badge.testId}
                                        >
                                            {entity[badge.saved]
                                                ? t(badge.label)
                                                : t('snap_bi.ui.not_set')}
                                        </Badge>
                                    ))}
                                </div>
                            </div>
                        ) : null}
                        <TextareaField
                            name="private_key_pem"
                            label={t('snap_bi.ui.form_private_key')}
                            rows={4}
                            placeholder={keptHint(entity?.has_private_key)}
                            className="sm:col-span-2"
                            data-testid="snap-bi-private-key"
                        />
                        <TextareaField
                            name="bank_public_key_pem"
                            label={t('snap_bi.ui.form_bank_public_key')}
                            rows={3}
                            placeholder={keptHint(entity?.has_bank_public_key)}
                            className="sm:col-span-2"
                            data-testid="snap-bi-bank-public-key"
                        />
                        <InputField
                            name="allowed_webhook_cidrs"
                            label={t('snap_bi.ui.form_allowed_cidrs')}
                            placeholder={t(
                                'snap_bi.ui.form_allowed_cidrs_placeholder',
                            )}
                            data-testid="snap-bi-allowed-cidrs"
                        />
                        <SwitchField
                            name="is_active"
                            label={t('snap_bi.ui.form_active')}
                            className="flex items-center justify-between gap-3 rounded-md bg-secondary p-3 sm:col-span-2"
                        />
                        <DialogFooter className="sm:col-span-2">
                            <Button
                                type="button"
                                variant="outline"
                                disabled={isLoading}
                                onClick={() => onOpenChange(false)}
                            >
                                {t('common.cancel')}
                            </Button>
                            <Button
                                type="submit"
                                disabled={isLoading}
                                data-testid="snap-bi-save"
                            >
                                {t('common.save')}
                            </Button>
                        </DialogFooter>
                    </form>
                </Form>
            </DialogContent>
        </Dialog>
    );
}
