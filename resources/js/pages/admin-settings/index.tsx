import {
    AssistantSettingsSection,
    type AssistantSettingsData,
} from '@/components/admin-settings/AssistantSettingsSection';
import {
    PaymentReminderSettings,
    type PaymentReminderSettingsData,
} from '@/components/admin-settings/PaymentReminderSettings';
import {
    PersonalDataSettings,
    type PersonalDataSettingsData,
} from '@/components/admin-settings/PersonalDataSettings';
import {
    SalesBackorderSettings,
    type SalesBackorderSettingsData,
} from '@/components/admin-settings/SalesBackorderSettings';
import { ThemePresetPicker } from '@/components/admin-settings/theme-preset-picker';
import { AsyncSelect } from '@/components/common/AsyncSelect';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
import {
    SecurityLogSettings,
    type SecurityLogSettingsData,
} from '@/components/security-logs/SecurityLogSettings';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import type { ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import { usePermissions } from '@/hooks/usePermissions';
import AdminSettingsLayout from '@/layouts/admin-settings/layout';
import AppLayout from '@/layouts/app-layout';
import axiosInstance from '@/lib/axios';
import { applyBrowserFavicon } from '@/lib/favicon';
import {
    applyThemePreset,
    normalizeThemePreset,
    type ThemePreset,
} from '@/lib/theme-presets';
import { type BreadcrumbItem } from '@/types';
import { setRegionalDateFormatSettings } from '@/utils/date-format';
import { mapFirstValidationErrors } from '@/utils/errorHandling';
import { setRegionalNumberFormatSettings } from '@/utils/number-format';
import { Transition } from '@headlessui/react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { Loader2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';
interface BrandingLimit {
    accept?: string;
    mime_types?: string[];
    max_kb?: number;
}

interface BrandingLimits {
    logo?: BrandingLimit;
    favicon?: BrandingLimit;
}

interface SettingsData {
    general?: {
        company_name?: string;
        company_address?: string;
        company_phone?: string;
        company_email?: string;
        company_logo_url?: string | null;
        company_favicon_url?: string | null;
        company_favicon_version?: string | number | null;
        branding_limits?: BrandingLimits;
        theme_preset?: string;
        contextual_help_enabled?: boolean;
    };
    regional?: {
        timezone?: string;
        currency?: string;
        date_format?: string;
        number_format_decimal?: string;
        number_format_thousand?: string;
        number_format_hide_decimal?: boolean;
    };
    smtp?: {
        mail_host?: string;
        mail_port?: string;
        mail_username?: string;
        mail_password?: { is_set: boolean; last4: string | null };
        mail_encryption?: string;
        mail_from_address?: string;
        mail_from_name?: string;
    };
    authentication?: {
        social_login_enabled?: boolean;
        password_login_enabled?: boolean;
        social_login_allow_personal?: boolean;
        social_login_auto_link_by_email?: boolean;
        social_login_jit_provisioning?: boolean;
        social_login_allowed_domains?: string[];
        social_login_allowed_tenants?: string[];
    };
    security?: SecurityLogSettingsData;
    accounting?: {
        asset_disposal_gain_account_id?: string | number | null;
        asset_disposal_gain_account_label?: string | null;
        asset_disposal_loss_account_id?: string | number | null;
        asset_disposal_loss_account_label?: string | null;
        inventory_in_transit_account_id?: string | number | null;
        inventory_in_transit_account_label?: string | null;
        fx_realized_gain_account_id?: string | number | null;
        fx_realized_gain_account_label?: string | null;
        fx_realized_loss_account_id?: string | number | null;
        fx_realized_loss_account_label?: string | null;
        fx_unrealized_gain_account_id?: string | number | null;
        fx_unrealized_gain_account_label?: string | null;
        fx_unrealized_loss_account_id?: string | number | null;
        fx_unrealized_loss_account_label?: string | null;
    };
    system_health?: Record<string, string | number | null | undefined>;
    backup?: Record<string, string | number | null | undefined>;
    assistant?: AssistantSettingsData;
    payment_reminder?: PaymentReminderSettingsData;
    personal_data?: PersonalDataSettingsData;
    sales?: SalesBackorderSettingsData;
}

function getBreadcrumbs(t: (key: string) => string): BreadcrumbItem[] {
    return [
        {
            title: t('nav.dashboard'),
            href: '/dashboard',
        },
        {
            title: t('admin.title'),
            href: '/admin-settings',
        },
    ];
}

const CURRENCY_OPTIONS = [
    { value: 'IDR', label: 'IDR - Indonesian Rupiah' },
] as const;

/**
 * Recommendations are separate from the server-enforced limits: the logo is
 * rendered at 20 px in the sidebar and up to 56 px in the admin preview, while
 * browser tabs show the favicon at 16–32 px.
 */
const BRANDING_RECOMMENDATION = {
    logo: { width: 512, height: 512 },
    favicon: { width: 32, height: 32 },
} as const;

function formatAcceptedFormats(accept?: string): string {
    if (!accept) {
        return '';
    }

    return accept
        .split(',')
        .map((extension) => extension.trim().replace(/^\./, '').toUpperCase())
        .filter(Boolean)
        .join(', ');
}

function kbToMb(maxKb?: number): number | undefined {
    return maxKb && maxKb > 0 ? maxKb / 1024 : undefined;
}

function formatMaxSize(maxKb?: number): string {
    if (!maxKb || maxKb <= 0) {
        return '';
    }

    if (maxKb >= 1024) {
        const megabytes = maxKb / 1024;

        return `${Number.isInteger(megabytes) ? megabytes : megabytes.toFixed(1)} MB`;
    }

    return `${maxKb} KB`;
}

function BrandingHint({
    limitsKey,
    recommendedKey,
    formats,
    max,
    width,
    height,
}: Readonly<{
    limitsKey: string;
    recommendedKey: string;
    formats: string;
    max: string;
    width: number;
    height: number;
}>) {
    const { t } = useTranslation();

    return (
        <span className="block space-y-1">
            <span className="block">{t(limitsKey, { formats, max })}</span>
            <span className="block">
                {t(recommendedKey, {
                    width: String(width),
                    height: String(height),
                })}
            </span>
        </span>
    );
}

async function submitJsonAdminSettings(
    e: React.SubmitEvent<HTMLFormElement>,
    setProcessing: (value: boolean) => void,
    setErrors: (value: Record<string, string>) => void,
    setRecentlySuccessful: (value: boolean) => void,
    onSaved?: () => Promise<void> | void,
) {
    e.preventDefault();
    setProcessing(true);
    setErrors({});
    setRecentlySuccessful(false);

    try {
        const formData = new FormData(e.currentTarget);
        await axiosInstance.put(
            '/api/admin-settings',
            Object.fromEntries(formData),
        );
        await onSaved?.();
        setRecentlySuccessful(true);
        setTimeout(() => setRecentlySuccessful(false), 3000);
    } catch (error: unknown) {
        const newErrors = mapFirstValidationErrors(error);
        if (Object.keys(newErrors).length > 0) {
            setErrors(newErrors);
        }
    } finally {
        setProcessing(false);
    }
}

function GeneralSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: SettingsData['general'];
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { themePreset: activeThemePreset } = useAuth();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [logoUpload, setLogoUpload] = useState<ChunkedUploadResult | null>(
        null,
    );
    const [faviconUpload, setFaviconUpload] =
        useState<ChunkedUploadResult | null>(null);
    const [faviconProcessing, setFaviconProcessing] = useState(false);
    const [faviconMessage, setFaviconMessage] = useState<{
        tone: 'success' | 'error';
        text: string;
    } | null>(null);
    const [themePreset, setThemePreset] = useState<ThemePreset>(() =>
        normalizeThemePreset(settings?.theme_preset ?? activeThemePreset),
    );
    const savedThemePresetRef = useRef<ThemePreset>(activeThemePreset);

    useEffect(() => {
        savedThemePresetRef.current = activeThemePreset;
    }, [activeThemePreset]);

    useEffect(
        () => () => {
            applyThemePreset(savedThemePresetRef.current);
        },
        [],
    );

    const handleThemePresetChange = (next: ThemePreset) => {
        applyThemePreset(next);
        setThemePreset(next);
    };

    const [helpEnabled, setHelpEnabled] = useState<boolean>(
        Boolean(settings?.contextual_help_enabled),
    );

    useEffect(() => {
        setHelpEnabled(Boolean(settings?.contextual_help_enabled));
    }, [settings?.contextual_help_enabled]);

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        try {
            const formData = new FormData(e.currentTarget);
            const payload = Object.fromEntries(formData.entries()) as Record<
                string,
                FormDataEntryValue
            >;

            delete payload.company_favicon;

            // Logo dikirim sebagai token chunk upload (#835); berkas sudah diunggah
            // lebih dulu, form hanya membawa `logo_upload_id`.
            if (logoUpload) {
                payload.logo_upload_id = logoUpload.uploadId;
            }

            await axiosInstance.post('/api/admin-settings', payload);

            await onSaved?.();
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            const newErrors = mapFirstValidationErrors(error);
            if (Object.keys(newErrors).length > 0) {
                setErrors(newErrors);
            }
        } finally {
            setProcessing(false);
        }
    };

    const runFaviconAction = async (
        action: () => Promise<void>,
        successText: string,
    ) => {
        setFaviconProcessing(true);
        setFaviconMessage(null);

        try {
            await action();
            await onSaved?.();
            setFaviconMessage({ tone: 'success', text: successText });
        } catch (error: unknown) {
            const newErrors = mapFirstValidationErrors(error);

            if (Object.keys(newErrors).length > 0) {
                setErrors((previous) => ({ ...previous, ...newErrors }));
            } else {
                setFaviconMessage({
                    tone: 'error',
                    text: t('admin_settings.favicon_upload_failed'),
                });
            }
        } finally {
            setFaviconProcessing(false);
        }
    };

    const handleFaviconUpload = async () => {
        if (!faviconUpload) {
            return;
        }

        setErrors((previous) => {
            const next = { ...previous };
            delete next.favicon_upload_id;

            return next;
        });

        await runFaviconAction(async () => {
            const response = await axiosInstance.post(
                '/api/admin-settings/favicon',
                { favicon_upload_id: faviconUpload.uploadId },
            );

            applyBrowserFavicon(
                response.data.company_favicon_url,
                response.data.company_favicon_version,
            );
            setFaviconUpload(null);
        }, t('admin.faviconUploaded'));
    };

    const handleFaviconReset = async () => {
        await runFaviconAction(async () => {
            const response = await axiosInstance.delete(
                '/api/admin-settings/favicon',
            );

            applyBrowserFavicon(null, response.data.company_favicon_version);
        }, t('admin.faviconReset'));
    };

    const logoLimit = settings?.branding_limits?.logo;
    const faviconLimit = settings?.branding_limits?.favicon;
    const logoFormats = formatAcceptedFormats(logoLimit?.accept ?? '.svg');
    const logoMaxSize = formatMaxSize(logoLimit?.max_kb ?? 2048);
    const faviconFormats = formatAcceptedFormats(
        faviconLimit?.accept ?? '.png,.ico,.svg,.webp',
    );
    const faviconMaxSize = formatMaxSize(faviconLimit?.max_kb ?? 512);

    return (
        <SettingsSection
            title={t('admin.general.title')}
            description={t('admin.general.description')}
            actions={
                <SettingsSaveButton
                    formId="general-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-general-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="general-settings-form"
                onSubmit={handleSubmit}
                data-testid="general-settings-form"
                encType="multipart/form-data"
            >
                <SettingsRow
                    label={t('admin.general.company_name')}
                    htmlFor="company_name"
                    description={t('admin.general.company_name_hint')}
                    error={errors.company_name}
                >
                    <Input
                        id="company_name"
                        name="company_name"
                        defaultValue={settings?.company_name ?? ''}
                        placeholder={t(
                            'admin.general.company_name_placeholder',
                        )}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('admin.general.company_address')}
                    htmlFor="company_address"
                    description={t('admin.general.company_address_hint')}
                    error={errors.company_address}
                >
                    <Input
                        id="company_address"
                        name="company_address"
                        defaultValue={settings?.company_address ?? ''}
                        placeholder={t(
                            'admin.general.company_address_placeholder',
                        )}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('admin.general.company_phone')}
                    htmlFor="company_phone"
                    description={t('admin.general.company_phone_hint')}
                    error={errors.company_phone}
                >
                    <Input
                        id="company_phone"
                        name="company_phone"
                        defaultValue={settings?.company_phone ?? ''}
                        placeholder={t(
                            'admin.general.company_phone_placeholder',
                        )}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('admin.general.company_email')}
                    htmlFor="company_email"
                    description={t('admin.general.company_email_hint')}
                    error={errors.company_email}
                >
                    <Input
                        id="company_email"
                        name="company_email"
                        type="email"
                        defaultValue={settings?.company_email ?? ''}
                        placeholder={t(
                            'admin.general.company_email_placeholder',
                        )}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('admin.general.company_logo')}
                    htmlFor="company_logo"
                    description={
                        <BrandingHint
                            limitsKey="admin.general.company_logo_limits"
                            recommendedKey="admin.general.company_logo_recommended"
                            formats={logoFormats}
                            max={logoMaxSize}
                            width={BRANDING_RECOMMENDATION.logo.width}
                            height={BRANDING_RECOMMENDATION.logo.height}
                        />
                    }
                    error={errors.company_logo}
                >
                    {settings?.company_logo_url && (
                        <img
                            src={settings.company_logo_url}
                            alt="Current company logo"
                            className="h-14 w-auto rounded-md bg-card object-contain p-2"
                        />
                    )}
                    <ChunkedFileInput
                        id="company_logo"
                        purpose="company_logo"
                        value={logoUpload}
                        onChange={setLogoUpload}
                        maxMb={kbToMb(logoLimit?.max_kb)}
                        accept=".svg,image/svg+xml"
                        buttonLabel={t('admin.selectLogo')}
                        disabled={!canEdit}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('admin.general.company_favicon')}
                    htmlFor="company_favicon"
                    description={
                        <BrandingHint
                            limitsKey="admin.general.company_favicon_limits"
                            recommendedKey="admin.general.company_favicon_recommended"
                            formats={faviconFormats}
                            max={faviconMaxSize}
                            width={BRANDING_RECOMMENDATION.favicon.width}
                            height={BRANDING_RECOMMENDATION.favicon.height}
                        />
                    }
                    error={errors.company_favicon}
                >
                    <div className="flex items-center gap-3">
                        <img
                            src={
                                settings?.company_favicon_url ?? '/favicon.svg'
                            }
                            alt={
                                settings?.company_favicon_url
                                    ? t('admin.faviconPreview')
                                    : t('admin.faviconDefaultPreview')
                            }
                            className="size-8 rounded-md bg-card object-contain p-1"
                            data-testid="company-favicon-preview"
                        />
                        <span className="text-xs text-muted-foreground">
                            {settings?.company_favicon_url
                                ? t('admin.faviconPreview')
                                : t('admin.faviconDefaultPreview')}
                        </span>
                    </div>
                    <ChunkedFileInput
                        id="company_favicon"
                        purpose="company_favicon"
                        value={faviconUpload}
                        onChange={(upload) => {
                            setFaviconUpload(upload);
                            setFaviconMessage(null);
                        }}
                        maxMb={kbToMb(faviconLimit?.max_kb)}
                        accept={faviconLimit?.accept ?? '.png,.ico,.svg,.webp'}
                        buttonLabel={t('admin.selectFavicon')}
                        disabled={!canEdit || faviconProcessing}
                    />
                    {canEdit && (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={handleFaviconUpload}
                                disabled={!faviconUpload || faviconProcessing}
                                data-testid="upload-company-favicon"
                            >
                                {faviconProcessing ? (
                                    <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                ) : null}
                                {t('admin.uploadFavicon')}
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={handleFaviconReset}
                                disabled={
                                    !settings?.company_favicon_url ||
                                    faviconProcessing
                                }
                                data-testid="reset-company-favicon"
                            >
                                {t('admin.resetFavicon')}
                            </Button>
                        </div>
                    )}
                    {faviconMessage && (
                        <p
                            className={
                                faviconMessage.tone === 'success'
                                    ? 'text-sm text-success'
                                    : 'text-sm text-destructive-foreground'
                            }
                            data-testid="company-favicon-message"
                        >
                            {faviconMessage.text}
                        </p>
                    )}
                </SettingsRow>

                <SettingsRow
                    label={t('admin.theme.label')}
                    description={t('admin.theme.description')}
                    error={errors.theme_preset}
                >
                    <ThemePresetPicker
                        value={themePreset}
                        onChange={handleThemePresetChange}
                        disabled={!canEdit}
                    />
                    <input
                        type="hidden"
                        name="theme_preset"
                        value={themePreset}
                    />
                </SettingsRow>

                <SettingsRow
                    label={t('pageHelp.settings_label')}
                    htmlFor="contextual_help_enabled"
                    description={t('pageHelp.settings_description')}
                    error={errors.contextual_help_enabled}
                >
                    <Checkbox
                        id="contextual_help_enabled"
                        checked={helpEnabled}
                        onCheckedChange={(checked) =>
                            setHelpEnabled(checked === true)
                        }
                        data-testid="contextual-help-enabled-checkbox"
                    />
                    <input
                        type="hidden"
                        name="contextual_help_enabled"
                        value={helpEnabled ? '1' : '0'}
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}

function RegionalSettings({
    settings,
}: Readonly<{
    settings: SettingsData['regional'];
}>) {
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [currency, setCurrency] = useState<string>(settings?.currency ?? '');
    const [hideDecimal, setHideDecimal] = useState<boolean>(
        Boolean(settings?.number_format_hide_decimal),
    );

    useEffect(() => {
        setCurrency(settings?.currency ?? '');
    }, [settings?.currency]);

    useEffect(() => {
        setHideDecimal(Boolean(settings?.number_format_hide_decimal));
    }, [settings?.number_format_hide_decimal]);

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        try {
            const formData = new FormData(e.currentTarget);
            formData.set('currency', currency);
            formData.set('number_format_hide_decimal', hideDecimal ? '1' : '0');

            const payload = Object.fromEntries(formData) as Record<
                string,
                string
            >;
            await axiosInstance.put('/api/admin-settings', payload);

            setRegionalNumberFormatSettings({
                currency,
                number_format_decimal: payload.number_format_decimal,
                number_format_thousand: payload.number_format_thousand,
                number_format_hide_decimal: hideDecimal,
            });
            setRegionalDateFormatSettings({
                date_format: payload.date_format,
            });

            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            const newErrors = mapFirstValidationErrors(error);
            if (Object.keys(newErrors).length > 0) {
                setErrors(newErrors);
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <SettingsSection
            title="Regional Settings"
            description="Configure currency and format preferences"
            actions={
                <SettingsSaveButton
                    formId="regional-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-regional-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="regional-settings-form"
                onSubmit={handleSubmit}
                data-testid="regional-settings-form"
            >
                <SettingsRow
                    label="Currency"
                    htmlFor="currency"
                    description="Default currency for amounts across all modules."
                    error={errors.currency}
                >
                    <Select value={currency} onValueChange={setCurrency}>
                        <SelectTrigger
                            id="currency"
                            className="w-full"
                            data-testid="currency-select-trigger"
                        >
                            <SelectValue placeholder="Select currency" />
                        </SelectTrigger>
                        <SelectContent>
                            {CURRENCY_OPTIONS.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <input type="hidden" name="currency" value={currency} />
                </SettingsRow>

                <SettingsRow
                    label="Date Format"
                    htmlFor="date_format"
                    description="PHP-style pattern, e.g. d/m/Y."
                    error={errors.date_format}
                >
                    <Input
                        id="date_format"
                        name="date_format"
                        defaultValue={settings?.date_format ?? 'd/m/Y'}
                        placeholder="e.g. d/m/Y"
                    />
                </SettingsRow>

                <SettingsRow
                    label="Decimal Separator"
                    htmlFor="number_format_decimal"
                    description="Character between whole and fractional digits."
                    error={errors.number_format_decimal}
                >
                    <Input
                        id="number_format_decimal"
                        name="number_format_decimal"
                        defaultValue={settings?.number_format_decimal ?? ','}
                        placeholder="e.g. ,"
                    />
                </SettingsRow>

                <SettingsRow
                    label="Thousand Separator"
                    htmlFor="number_format_thousand"
                    description="Character between groups of thousands."
                    error={errors.number_format_thousand}
                >
                    <Input
                        id="number_format_thousand"
                        name="number_format_thousand"
                        defaultValue={settings?.number_format_thousand ?? '.'}
                        placeholder="e.g. ."
                    />
                </SettingsRow>

                <SettingsRow
                    label="Hide Decimal Separator"
                    htmlFor="number_format_hide_decimal"
                    description="Jika aktif, semua modul menampilkan angka tanpa desimal."
                    error={errors.number_format_hide_decimal}
                >
                    <Checkbox
                        id="number_format_hide_decimal"
                        checked={hideDecimal}
                        onCheckedChange={(checked) =>
                            setHideDecimal(checked === true)
                        }
                        data-testid="hide-decimal-checkbox"
                    />
                    <input
                        type="hidden"
                        name="number_format_hide_decimal"
                        value={hideDecimal ? '1' : '0'}
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}

function SmtpSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: SettingsData['smtp'];
    onSaved?: () => Promise<void> | void;
}>) {
    const { can } = usePermissions();
    const [clearMailPassword, setClearMailPassword] = useState(false);
    const mailPasswordRef = useRef<HTMLInputElement>(null);
    const mailPasswordSet = Boolean(settings?.mail_password?.is_set);
    const mailPasswordLast4 = settings?.mail_password?.last4;
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const [testProcessing, setTestProcessing] = useState(false);
    const [testRecentlySuccessful, setTestRecentlySuccessful] = useState(false);
    const [testErrors, setTestErrors] = useState<Record<string, string>>({});

    const handleTestSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setTestProcessing(true);
        setTestErrors({});
        setTestRecentlySuccessful(false);

        try {
            const formData = new FormData(e.currentTarget);
            await axiosInstance.post(
                '/api/admin-settings/test-smtp',
                Object.fromEntries(formData),
            );
            setTestRecentlySuccessful(true);
            setTimeout(() => setTestRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            if (axios.isAxiosError(error)) {
                if (error.response?.status === 422) {
                    const newErrors = mapFirstValidationErrors(error);
                    setTestErrors(newErrors);
                } else if (error.response?.data?.message) {
                    setTestErrors({ test_email: error.response.data.message });
                }
            }
        } finally {
            setTestProcessing(false);
        }
    };

    return (
        <div className="space-y-12">
            <SettingsSection
                title="SMTP Settings"
                description="Configure outgoing email server (SMTP) details"
                actions={
                    <SettingsSaveButton
                        formId="smtp-settings-form"
                        processing={processing}
                        recentlySuccessful={recentlySuccessful}
                        testId="save-smtp-settings"
                        hidden={!canEdit}
                    />
                }
            >
                <form
                    id="smtp-settings-form"
                    onSubmit={(e) =>
                        submitJsonAdminSettings(
                            e,
                            setProcessing,
                            setErrors,
                            setRecentlySuccessful,
                            async () => {
                                setClearMailPassword(false);
                                // Input uncontrolled: kosongkan agar password yang diketik tidak tertinggal di DOM.
                                if (mailPasswordRef.current) {
                                    mailPasswordRef.current.value = '';
                                }
                                await onSaved?.();
                            },
                        )
                    }
                    data-testid="smtp-settings-form"
                >
                    <SettingsRow
                        label="Mail Host"
                        htmlFor="mail_host"
                        description="Hostname of the outgoing mail server."
                        error={errors.mail_host}
                    >
                        <Input
                            id="mail_host"
                            name="mail_host"
                            defaultValue={settings?.mail_host ?? ''}
                            placeholder="e.g. smtp.mailgun.org"
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="Mail Port"
                        htmlFor="mail_port"
                        description="Usually 587 (TLS) or 465 (SSL)."
                        error={errors.mail_port}
                    >
                        <Input
                            id="mail_port"
                            name="mail_port"
                            defaultValue={settings?.mail_port ?? ''}
                            placeholder="e.g. 587"
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="Mail Username"
                        htmlFor="mail_username"
                        description="Account used to authenticate with the server."
                        error={errors.mail_username}
                    >
                        <Input
                            id="mail_username"
                            name="mail_username"
                            defaultValue={settings?.mail_username ?? ''}
                            placeholder="e.g. postmaster@yourdomain.com"
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="Mail Password"
                        htmlFor="mail_password"
                        description="Password or app token for the account above."
                        error={errors.mail_password}
                    >
                        <div className="flex flex-wrap items-center gap-2">
                            <span
                                className="text-sm text-muted-foreground"
                                data-testid="mail-password-status"
                            >
                                {clearMailPassword
                                    ? 'Will be removed on save'
                                    : mailPasswordSet
                                      ? `Saved${mailPasswordLast4 ? ` (••••${mailPasswordLast4})` : ''}`
                                      : 'Not set'}
                            </span>
                            {mailPasswordSet && (
                                <Button
                                    type="button"
                                    variant={
                                        clearMailPassword
                                            ? 'secondary'
                                            : 'destructive-soft'
                                    }
                                    size="sm"
                                    disabled={!canEdit}
                                    onClick={() =>
                                        setClearMailPassword(!clearMailPassword)
                                    }
                                >
                                    {clearMailPassword
                                        ? 'Cancel removal'
                                        : 'Remove password'}
                                </Button>
                            )}
                        </div>
                        <Input
                            id="mail_password"
                            ref={mailPasswordRef}
                            name="mail_password"
                            type="password"
                            autoComplete="new-password"
                            disabled={clearMailPassword}
                            placeholder="Leave empty to keep the current password"
                        />
                        <input
                            type="hidden"
                            name="mail_password_clear"
                            value={clearMailPassword ? '1' : '0'}
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="Mail Encryption"
                        htmlFor="mail_encryption"
                        description="tls, ssl, or leave empty for none."
                        error={errors.mail_encryption}
                    >
                        <Input
                            id="mail_encryption"
                            name="mail_encryption"
                            defaultValue={settings?.mail_encryption ?? ''}
                            placeholder="e.g. tls, ssl, or leave empty"
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="From Address"
                        htmlFor="mail_from_address"
                        description="Sender address shown to recipients."
                        error={errors.mail_from_address}
                    >
                        <Input
                            id="mail_from_address"
                            name="mail_from_address"
                            type="email"
                            defaultValue={settings?.mail_from_address ?? ''}
                            placeholder="e.g. noreply@yourdomain.com"
                        />
                    </SettingsRow>
                    <SettingsRow
                        label="From Name"
                        htmlFor="mail_from_name"
                        description="Sender name shown to recipients."
                        error={errors.mail_from_name}
                    >
                        <Input
                            id="mail_from_name"
                            name="mail_from_name"
                            defaultValue={settings?.mail_from_name ?? ''}
                            placeholder="e.g. My Company"
                        />
                    </SettingsRow>
                </form>
            </SettingsSection>

            <SettingsSection
                title="Test SMTP Configuration"
                description="Send a test email to verify your settings are correct"
            >
                <form onSubmit={handleTestSubmit} data-testid="test-smtp-form">
                    <SettingsRow
                        label="Test Email"
                        htmlFor="test_email"
                        description="Recipient for the test message. Save your settings first."
                        error={testErrors.test_email}
                    >
                        <div className="flex gap-2">
                            <Input
                                id="test_email"
                                name="test_email"
                                type="email"
                                placeholder="Enter email to test..."
                                className="flex-1"
                            />
                            {canEdit && (
                                <Button
                                    variant="secondary"
                                    disabled={testProcessing}
                                    data-testid="send-test-email"
                                >
                                    {testProcessing ? (
                                        <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                                    ) : null}
                                    {testProcessing
                                        ? 'Sending...'
                                        : 'Send Test Email'}
                                </Button>
                            )}
                        </div>
                        <Transition
                            show={testRecentlySuccessful}
                            enter="transition ease-in-out duration-300"
                            enterFrom="opacity-0"
                            leave="transition ease-in-out duration-300"
                            leaveTo="opacity-0"
                        >
                            <p className="text-sm text-success">
                                Test email sent successfully! Check your inbox.
                            </p>
                        </Transition>
                    </SettingsRow>
                </form>
            </SettingsSection>
        </div>
    );
}

interface AdminSettingsResponse {
    settings: SettingsData;
}

function AuthenticationSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: SettingsData['authentication'];
    onSaved?: () => Promise<void> | void;
}>) {
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [socialEnabled, setSocialEnabled] = useState(
        settings?.social_login_enabled ?? true,
    );
    const [passwordEnabled, setPasswordEnabled] = useState(
        settings?.password_login_enabled ?? true,
    );
    const [personalEnabled, setPersonalEnabled] = useState(
        settings?.social_login_allow_personal ?? false,
    );
    const [autoLink, setAutoLink] = useState(
        settings?.social_login_auto_link_by_email ?? false,
    );
    const [jit, setJit] = useState(
        settings?.social_login_jit_provisioning ?? false,
    );

    const handleSubmit = (e: React.SubmitEvent<HTMLFormElement>) =>
        submitJsonAdminSettings(
            e,
            setProcessing,
            setErrors,
            setRecentlySuccessful,
            onSaved,
        );

    const toggles = [
        {
            key: 'social_login_enabled',
            label: 'Enable social login',
            description:
                'Allow sign in with Google Workspace or Microsoft 365.',
            checked: socialEnabled,
            set: setSocialEnabled,
            testId: 'social-login-enabled',
        },
        {
            key: 'password_login_enabled',
            label: 'Enable password login',
            description: 'Allow the email and password form on the login page.',
            checked: passwordEnabled,
            set: setPasswordEnabled,
            testId: 'password-login-enabled',
        },
        {
            key: 'social_login_allow_personal',
            label: 'Allow personal accounts',
            description:
                'Allow personal Google or Microsoft accounts (off by default).',
            checked: personalEnabled,
            set: setPersonalEnabled,
            testId: 'social-login-personal',
        },
        {
            key: 'social_login_auto_link_by_email',
            label: 'Auto-link by email',
            description:
                'Link a social profile automatically when the email matches.',
            checked: autoLink,
            set: setAutoLink,
            testId: 'social-login-auto-link',
        },
        {
            key: 'social_login_jit_provisioning',
            label: 'Auto-create users',
            description:
                'Create a user on first social sign in. HR provisioning is still required.',
            checked: jit,
            set: setJit,
            testId: 'social-login-jit',
        },
    ];

    return (
        <SettingsSection
            title="Authentication"
            description="Manage sign-in methods and allowed organizations"
            actions={
                <SettingsSaveButton
                    formId="authentication-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-authentication-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="authentication-settings-form"
                onSubmit={handleSubmit}
                data-testid="authentication-settings-form"
            >
                {toggles.map((toggle) => (
                    <SettingsRow
                        key={toggle.key}
                        label={toggle.label}
                        htmlFor={toggle.key}
                        description={toggle.description}
                        error={errors[toggle.key]}
                    >
                        <Checkbox
                            id={toggle.key}
                            checked={toggle.checked}
                            onCheckedChange={(checked) =>
                                toggle.set(checked === true)
                            }
                            data-testid={toggle.testId}
                        />
                        <input
                            type="hidden"
                            name={toggle.key}
                            value={toggle.checked ? '1' : '0'}
                        />
                    </SettingsRow>
                ))}

                <SettingsRow
                    label="Allowed email domains"
                    htmlFor="social_login_allowed_domains"
                    description="Comma-separated. Leave empty to deny all Workspace sign-ins."
                    error={errors.social_login_allowed_domains}
                >
                    <Textarea
                        id="social_login_allowed_domains"
                        name="social_login_allowed_domains"
                        defaultValue={(
                            settings?.social_login_allowed_domains ?? []
                        ).join(', ')}
                        placeholder="example.com, subsidiary.example"
                        rows={3}
                        data-testid="social-allowed-domains"
                    />
                </SettingsRow>

                <SettingsRow
                    label="Allowed Microsoft tenants"
                    htmlFor="social_login_allowed_tenants"
                    description="Comma-separated. Leave empty to deny all Microsoft 365 sign-ins."
                    error={errors.social_login_allowed_tenants}
                >
                    <Textarea
                        id="social_login_allowed_tenants"
                        name="social_login_allowed_tenants"
                        defaultValue={(
                            settings?.social_login_allowed_tenants ?? []
                        ).join(', ')}
                        placeholder="tenant-id"
                        rows={3}
                        data-testid="social-allowed-tenants"
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}

type LeafAccount = { id: number; code?: string; name: string };

function DisposalAccountField({
    id,
    label,
    description,
    value,
    initialLabel,
    onChange,
    disabled,
    error,
}: Readonly<{
    id: string;
    label: string;
    description: string;
    value: string;
    initialLabel: string;
    onChange: (value: string) => void;
    disabled: boolean;
    error?: string;
}>) {
    const { t } = useTranslation();

    return (
        <SettingsRow
            label={label}
            htmlFor={id}
            description={description}
            error={error}
        >
            <AsyncSelect<LeafAccount>
                value={value || undefined}
                onValueChange={onChange}
                url="/api/accounts?is_active=1&has_children=0"
                label={label}
                placeholder={t('admin.accounting.placeholder')}
                initialLabel={initialLabel}
                labelFn={(item) =>
                    `${item.code ? `${item.code} - ` : ''}${item.name}`
                }
                disabled={disabled}
            />
        </SettingsRow>
    );
}

type FxAccountFieldKey =
    | 'fx_realized_gain_account_id'
    | 'fx_realized_loss_account_id'
    | 'fx_unrealized_gain_account_id'
    | 'fx_unrealized_loss_account_id';

const FX_ACCOUNT_FIELDS: ReadonlyArray<{
    key: FxAccountFieldKey;
    labelKey: FxAccountLabelField;
    translationKey: string;
    hintKey: string;
}> = [
    {
        key: 'fx_realized_gain_account_id',
        labelKey: 'fx_realized_gain_account_label',
        translationKey: 'admin.accounting.fxRealizedGainLabel',
        hintKey: 'admin.accounting.fxRealizedGainHint',
    },
    {
        key: 'fx_realized_loss_account_id',
        labelKey: 'fx_realized_loss_account_label',
        translationKey: 'admin.accounting.fxRealizedLossLabel',
        hintKey: 'admin.accounting.fxRealizedLossHint',
    },
    {
        key: 'fx_unrealized_gain_account_id',
        labelKey: 'fx_unrealized_gain_account_label',
        translationKey: 'admin.accounting.fxUnrealizedGainLabel',
        hintKey: 'admin.accounting.fxUnrealizedGainHint',
    },
    {
        key: 'fx_unrealized_loss_account_id',
        labelKey: 'fx_unrealized_loss_account_label',
        translationKey: 'admin.accounting.fxUnrealizedLossLabel',
        hintKey: 'admin.accounting.fxUnrealizedLossHint',
    },
];

type FxAccountLabelField =
    | 'fx_realized_gain_account_label'
    | 'fx_realized_loss_account_label'
    | 'fx_unrealized_gain_account_label'
    | 'fx_unrealized_loss_account_label';

function fxAccountFields(settings: SettingsData['accounting']) {
    return FX_ACCOUNT_FIELDS.map((field) => ({
        ...field,
        initialLabel: settings?.[field.labelKey] ?? '',
    }));
}

function AccountingSettings({
    settings,
    onSaved,
}: Readonly<{
    settings: SettingsData['accounting'];
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [gainId, setGainId] = useState(
        String(settings?.asset_disposal_gain_account_id ?? ''),
    );
    const [lossId, setLossId] = useState(
        String(settings?.asset_disposal_loss_account_id ?? ''),
    );
    const [inTransitId, setInTransitId] = useState(
        String(settings?.inventory_in_transit_account_id ?? ''),
    );
    const [fxAccountIds, setFxAccountIds] = useState<
        Record<FxAccountFieldKey, string>
    >(() => ({
        fx_realized_gain_account_id: String(
            settings?.fx_realized_gain_account_id ?? '',
        ),
        fx_realized_loss_account_id: String(
            settings?.fx_realized_loss_account_id ?? '',
        ),
        fx_unrealized_gain_account_id: String(
            settings?.fx_unrealized_gain_account_id ?? '',
        ),
        fx_unrealized_loss_account_id: String(
            settings?.fx_unrealized_loss_account_id ?? '',
        ),
    }));

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        try {
            await axiosInstance.put('/api/admin-settings', {
                asset_disposal_gain_account_id: gainId || null,
                asset_disposal_loss_account_id: lossId || null,
                inventory_in_transit_account_id: inTransitId || null,
                ...Object.fromEntries(
                    FX_ACCOUNT_FIELDS.map(({ key }) => [
                        key,
                        fxAccountIds[key] || null,
                    ]),
                ),
            });
            await onSaved?.();
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 3000);
        } catch (error: unknown) {
            const newErrors = mapFirstValidationErrors(error);
            if (Object.keys(newErrors).length > 0) {
                setErrors(newErrors);
            }
        } finally {
            setProcessing(false);
        }
    };

    return (
        <SettingsSection
            title={t('admin.accounting.title')}
            description={t('admin.accounting.description')}
            actions={
                <SettingsSaveButton
                    formId="accounting-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-accounting-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="accounting-settings-form"
                onSubmit={handleSubmit}
                data-testid="accounting-settings-form"
            >
                <DisposalAccountField
                    id="asset_disposal_gain_account_id"
                    label={t('admin.accounting.gainLabel')}
                    description={t('admin.accounting.gainHint')}
                    value={gainId}
                    initialLabel={
                        settings?.asset_disposal_gain_account_label ?? ''
                    }
                    onChange={setGainId}
                    disabled={!canEdit}
                    error={errors.asset_disposal_gain_account_id}
                />
                <DisposalAccountField
                    id="asset_disposal_loss_account_id"
                    label={t('admin.accounting.lossLabel')}
                    description={t('admin.accounting.lossHint')}
                    value={lossId}
                    initialLabel={
                        settings?.asset_disposal_loss_account_label ?? ''
                    }
                    onChange={setLossId}
                    disabled={!canEdit}
                    error={errors.asset_disposal_loss_account_id}
                />
                <DisposalAccountField
                    id="inventory_in_transit_account_id"
                    label={t('admin.accounting.inTransitLabel')}
                    description={t('admin.accounting.inTransitHint')}
                    value={inTransitId}
                    initialLabel={
                        settings?.inventory_in_transit_account_label ?? ''
                    }
                    onChange={setInTransitId}
                    disabled={!canEdit}
                    error={errors.inventory_in_transit_account_id}
                />
                {fxAccountFields(settings).map(
                    ({ key, translationKey, hintKey, initialLabel }) => (
                        <DisposalAccountField
                            key={key}
                            id={key}
                            label={t(translationKey)}
                            description={t(hintKey)}
                            value={fxAccountIds[key]}
                            initialLabel={initialLabel}
                            onChange={(next) =>
                                setFxAccountIds((prev) => ({
                                    ...prev,
                                    [key]: next,
                                }))
                            }
                            disabled={!canEdit}
                            error={errors[key]}
                        />
                    ),
                )}
            </form>
        </SettingsSection>
    );
}

const SYSTEM_HEALTH_NUMBER_FIELDS = [
    {
        key: 'system_health_disk_warning_percent',
        label: 'Disk: peringatan di atas (%)',
    },
    {
        key: 'system_health_disk_failed_percent',
        label: 'Disk: gagal di atas (%)',
    },
    {
        key: 'system_health_memory_warning_percent',
        label: 'Memori container: peringatan di atas (%)',
    },
    {
        key: 'system_health_memory_failed_percent',
        label: 'Memori container: gagal di atas (%)',
    },
    {
        key: 'system_health_queue_failed_jobs_warning',
        label: 'Antrian: job gagal peringatan (jumlah)',
    },
    {
        key: 'system_health_scheduler_stale_minutes',
        label: 'Scheduler: tidak berjalan lebih dari (menit)',
    },
    {
        key: 'system_health_db_connections_warning',
        label: 'Database: koneksi aktif peringatan (jumlah)',
    },
] as const;

function SystemHealthSettings({
    settings,
}: Readonly<{ settings: SettingsData['system_health'] }>) {
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const handleSubmit = (e: React.SubmitEvent<HTMLFormElement>) =>
        submitJsonAdminSettings(
            e,
            setProcessing,
            setErrors,
            setRecentlySuccessful,
        );

    return (
        <SettingsSection
            title="Kesehatan Sistem"
            description="Ambang peringatan dan alamat notifikasi untuk pemeriksaan kesehatan sistem"
            actions={
                <SettingsSaveButton
                    formId="system-health-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-system-health-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="system-health-settings-form"
                onSubmit={handleSubmit}
                data-testid="system-health-settings-form"
            >
                {SYSTEM_HEALTH_NUMBER_FIELDS.map((field) => (
                    <SettingsRow
                        key={field.key}
                        label={field.label}
                        htmlFor={field.key}
                        error={errors[field.key]}
                    >
                        <Input
                            id={field.key}
                            name={field.key}
                            type="number"
                            inputMode="numeric"
                            min={0}
                            disabled={!canEdit}
                            defaultValue={settings?.[field.key] ?? ''}
                        />
                    </SettingsRow>
                ))}

                <SettingsRow
                    label="Email notifikasi"
                    htmlFor="system_health_alert_email"
                    description="Alamat admin IT yang menerima notifikasi saat status berubah. Kosongkan untuk tidak mengirim email."
                    error={errors.system_health_alert_email}
                >
                    <Input
                        id="system_health_alert_email"
                        name="system_health_alert_email"
                        type="email"
                        disabled={!canEdit}
                        defaultValue={
                            (settings?.system_health_alert_email as string) ??
                            ''
                        }
                    />
                </SettingsRow>
            </form>
        </SettingsSection>
    );
}

const BACKUP_NUMBER_FIELDS = [
    {
        key: 'backup_keep_all_days',
        labelKey: 'admin.backup.keep_all_label',
        hintKey: 'admin.backup.keep_all_hint',
        min: 1,
        max: 90,
    },
    {
        key: 'backup_keep_daily_days',
        labelKey: 'admin.backup.keep_daily_label',
        hintKey: 'admin.backup.keep_daily_hint',
        min: 1,
        max: 365,
    },
    {
        key: 'backup_keep_weekly_weeks',
        labelKey: 'admin.backup.keep_weekly_label',
        hintKey: 'admin.backup.keep_weekly_hint',
        min: 0,
        max: 104,
    },
    {
        key: 'backup_keep_monthly_months',
        labelKey: 'admin.backup.keep_monthly_label',
        hintKey: 'admin.backup.keep_monthly_hint',
        min: 0,
        max: 60,
    },
    {
        key: 'backup_keep_yearly_years',
        labelKey: 'admin.backup.keep_yearly_label',
        hintKey: 'admin.backup.keep_yearly_hint',
        min: 0,
        max: 10,
    },
    {
        key: 'backup_max_storage_mb',
        labelKey: 'admin.backup.max_storage_label',
        hintKey: 'admin.backup.max_storage_hint',
        min: 100,
        max: 100000,
    },
] as const;

function BackupSettings({
    settings,
}: Readonly<{ settings: SettingsData['backup'] }>) {
    const { can } = usePermissions();
    const { t } = useTranslation();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const handleSubmit = (e: React.SubmitEvent<HTMLFormElement>) =>
        submitJsonAdminSettings(
            e,
            setProcessing,
            setErrors,
            setRecentlySuccessful,
        );

    return (
        <SettingsSection
            title={t('admin.backup.title')}
            description={t('admin.backup.description')}
            actions={
                <SettingsSaveButton
                    formId="backup-settings-form"
                    processing={processing}
                    recentlySuccessful={recentlySuccessful}
                    testId="save-backup-settings"
                    hidden={!canEdit}
                />
            }
        >
            <form
                id="backup-settings-form"
                onSubmit={handleSubmit}
                data-testid="backup-settings-form"
            >
                {BACKUP_NUMBER_FIELDS.map((field) => (
                    <SettingsRow
                        key={field.key}
                        label={t(field.labelKey)}
                        htmlFor={field.key}
                        description={t(field.hintKey)}
                        error={errors[field.key]}
                    >
                        <Input
                            id={field.key}
                            name={field.key}
                            type="number"
                            inputMode="numeric"
                            min={field.min}
                            max={field.max}
                            disabled={!canEdit}
                            defaultValue={settings?.[field.key] ?? ''}
                        />
                    </SettingsRow>
                ))}
            </form>
        </SettingsSection>
    );
}

export default function AdminSettings() {
    const [searchParams] = useSearchParams();
    const currentGroup = searchParams.get('group') || 'general';
    const queryClient = useQueryClient();
    const { refreshAuth } = useAuth();
    const { t } = useTranslation();
    const breadcrumbs = getBreadcrumbs(t);

    const handleGeneralSettingsSaved = useCallback(async () => {
        await queryClient.invalidateQueries({ queryKey: ['admin-settings'] });
        await queryClient.refetchQueries({
            queryKey: ['admin-settings'],
            type: 'active',
        });
        await refreshAuth();
    }, [queryClient, refreshAuth]);

    const { data, isLoading, error } = useQuery<AdminSettingsResponse>({
        queryKey: ['admin-settings'],
        queryFn: async () => {
            const response = await axiosInstance.get('/api/admin-settings');
            return response.data;
        },
    });

    if (isLoading) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Helmet>
                    <title>{t('admin.title')}</title>
                </Helmet>
                <div className="flex h-full items-center justify-center p-4">
                    <Loader2 className="mr-2 h-6 w-6 animate-spin text-muted-foreground" />
                    <span>Loading settings...</span>
                </div>
            </AppLayout>
        );
    }

    if (error || !data) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Helmet>
                    <title>{t('admin.title')}</title>
                </Helmet>
                <div className="flex h-full items-center justify-center p-4 text-destructive">
                    Error loading settings.
                </div>
            </AppLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>{t('admin.title')}</title>
            </Helmet>

            <AdminSettingsLayout currentGroup={currentGroup}>
                {currentGroup === 'general' && (
                    <GeneralSettings
                        settings={data?.settings?.general}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'regional' && (
                    <RegionalSettings settings={data?.settings?.regional} />
                )}
                {currentGroup === 'smtp' && (
                    <SmtpSettings
                        settings={data?.settings?.smtp}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'payment_reminder' && (
                    <PaymentReminderSettings
                        settings={data?.settings?.payment_reminder}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'personal_data' && (
                    <PersonalDataSettings
                        settings={data?.settings?.personal_data}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'sales' && (
                    <SalesBackorderSettings
                        settings={data?.settings?.sales}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'authentication' && (
                    <AuthenticationSettings
                        settings={data?.settings?.authentication}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'accounting' && (
                    <AccountingSettings
                        settings={data?.settings?.accounting}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'security-logs' && (
                    <SecurityLogSettings
                        settings={data?.settings?.security}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
                {currentGroup === 'system_health' && (
                    <SystemHealthSettings
                        settings={data?.settings?.system_health}
                    />
                )}
                {currentGroup === 'backup' && (
                    <BackupSettings settings={data?.settings?.backup} />
                )}
                {currentGroup === 'assistant' && (
                    <AssistantSettingsSection
                        settings={data?.settings?.assistant}
                        onSaved={handleGeneralSettingsSaved}
                    />
                )}
            </AdminSettingsLayout>
        </AppLayout>
    );
}
