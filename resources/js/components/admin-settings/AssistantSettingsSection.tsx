import { AssistantConnectionTestPanel } from '@/components/admin-settings/AssistantConnectionTestPanel';
import {
    SettingsRow,
    SettingsSaveButton,
    SettingsSection,
} from '@/components/common/settings';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { mapFirstValidationErrors } from '@/utils/errorHandling';
import { useState } from 'react';

export type AssistantMode = 'off' | 'guide_only' | 'llm';

export interface AssistantApiKeyStatus {
    is_set: boolean;
    last4: string | null;
}

export interface AssistantSettingsData {
    assistant_enabled?: boolean;
    assistant_mode?: AssistantMode;
    assistant_base_url?: string;
    assistant_model?: string;
    assistant_api_key?: AssistantApiKeyStatus;
    assistant_supports_tools?: boolean;
    assistant_supports_stream_usage?: boolean;
    assistant_max_context_units?: number | string;
    assistant_max_output_units?: number | string;
    assistant_daily_budget_units?: number | string;
    assistant_timeout_connect?: number | string;
    assistant_timeout_total?: number | string;
    assistant_pseudonymize_people?: boolean;
    assistant_price_input_per_million?: string;
    assistant_price_output_per_million?: string;
}

const MODES: AssistantMode[] = ['off', 'guide_only', 'llm'];

const FORM_ID = 'assistant-settings-form';

/**
 * Menyusun teks status kunci dari bentuk masker server. Nilai mentah tidak pernah
 * sampai ke klien; hanya `last4` yang ditampilkan.
 */
export function describeApiKeyStatus(
    status: AssistantApiKeyStatus | undefined,
    t: (key: string, params?: Record<string, string>) => string,
): { label: string; masked: string | null; isSet: boolean } {
    if (!status?.is_set) {
        return {
            label: t('admin.assistant.key_status_unset'),
            masked: null,
            isSet: false,
        };
    }

    if (status.last4) {
        return {
            label: t('admin.assistant.key_status_set_masked'),
            masked: `••••${status.last4}`,
            isSet: true,
        };
    }

    return {
        label: t('admin.assistant.key_status_set'),
        masked: null,
        isSet: true,
    };
}

/**
 * Bagian API key: status masker, input kosong (tidak mengubah kunci lama),
 * dan tombol hapus yang hanya menandai penghapusan sampai form disimpan.
 */
function AssistantApiKeyField({
    status,
    clearRequested,
    onClearRequestedChange,
    error,
    disabled,
}: Readonly<{
    status: AssistantApiKeyStatus | undefined;
    clearRequested: boolean;
    onClearRequestedChange: (value: boolean) => void;
    error?: string;
    disabled: boolean;
}>) {
    const { t } = useTranslation();
    const keyStatus = describeApiKeyStatus(status, t);

    return (
        <SettingsRow
            label={t('admin.assistant.api_key')}
            htmlFor="assistant_api_key"
            description={t('admin.assistant.api_key_hint')}
            error={error}
        >
            <div className="flex flex-wrap items-center gap-2">
                <Badge
                    variant={
                        keyStatus.isSet && !clearRequested
                            ? 'success'
                            : 'neutral'
                    }
                    data-testid="assistant-api-key-status"
                >
                    {clearRequested
                        ? t('admin.assistant.key_status_will_clear')
                        : keyStatus.masked
                          ? `${keyStatus.label}: ${keyStatus.masked}`
                          : keyStatus.label}
                </Badge>
                {keyStatus.isSet && (
                    <Button
                        type="button"
                        variant={
                            clearRequested ? 'secondary' : 'destructive-soft'
                        }
                        size="sm"
                        disabled={disabled}
                        onClick={() => onClearRequestedChange(!clearRequested)}
                        data-testid="assistant-api-key-clear-toggle"
                    >
                        {clearRequested
                            ? t('admin.assistant.key_clear_cancel')
                            : t('admin.assistant.key_clear')}
                    </Button>
                )}
            </div>
            <Input
                id="assistant_api_key"
                name="assistant_api_key"
                type="password"
                autoComplete="new-password"
                placeholder={t('admin.assistant.api_key_placeholder')}
                disabled={disabled || clearRequested}
                data-testid="assistant-api-key-input"
            />
            <input
                type="hidden"
                name="assistant_api_key_clear"
                value={clearRequested ? '1' : '0'}
            />
        </SettingsRow>
    );
}

function ToggleRow({
    id,
    name,
    label,
    description,
    checked,
    onCheckedChange,
    disabled,
    error,
    testId,
}: Readonly<{
    id: string;
    name: string;
    label: string;
    description?: string;
    checked: boolean;
    onCheckedChange: (value: boolean) => void;
    disabled: boolean;
    error?: string;
    testId: string;
}>) {
    return (
        <SettingsRow
            label={label}
            htmlFor={id}
            description={description}
            error={error}
        >
            <Switch
                id={id}
                checked={checked}
                onCheckedChange={onCheckedChange}
                disabled={disabled}
                data-testid={testId}
            />
            <input type="hidden" name={name} value={checked ? '1' : '0'} />
        </SettingsRow>
    );
}

function NumberRow({
    id,
    label,
    description,
    defaultValue,
    min,
    max,
    step,
    placeholder,
    disabled,
    error,
}: Readonly<{
    id: string;
    label: string;
    description?: string;
    defaultValue: string | number;
    min?: number;
    max?: number;
    step?: string;
    placeholder?: string;
    disabled: boolean;
    error?: string;
}>) {
    return (
        <SettingsRow
            label={label}
            htmlFor={id}
            description={description}
            error={error}
        >
            <Input
                id={id}
                name={id}
                type="number"
                inputMode={step ? 'decimal' : 'numeric'}
                min={min}
                max={max}
                step={step}
                defaultValue={defaultValue}
                placeholder={placeholder}
                disabled={disabled}
            />
        </SettingsRow>
    );
}

/**
 * Pengaturan Asisten AI (grup `assistant`, rancangan v4 §3.6, §5, §6.4).
 * Disimpan lewat PUT /api/admin-settings yang sama dengan seksi lain.
 */
export function AssistantSettingsSection({
    settings,
    onSaved,
}: Readonly<{
    settings: AssistantSettingsData | undefined;
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');
    const [processing, setProcessing] = useState(false);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const [enabled, setEnabled] = useState(
        settings?.assistant_enabled ?? false,
    );
    const [mode, setMode] = useState<AssistantMode>(
        settings?.assistant_mode ?? 'off',
    );
    const [supportsTools, setSupportsTools] = useState(
        settings?.assistant_supports_tools ?? false,
    );
    const [supportsStreamUsage, setSupportsStreamUsage] = useState(
        settings?.assistant_supports_stream_usage ?? false,
    );
    const [pseudonymize, setPseudonymize] = useState(
        settings?.assistant_pseudonymize_people ?? false,
    );
    const [clearApiKey, setClearApiKey] = useState(false);

    const isLlm = mode === 'llm';
    const disabled = !canEdit;

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        setRecentlySuccessful(false);

        try {
            const formData = new FormData(e.currentTarget);
            const payload = Object.fromEntries(formData.entries());

            // Kunci kosong tidak dikirim agar kunci tersimpan tidak tertimpa.
            if (payload.assistant_api_key === '') {
                delete payload.assistant_api_key;
            }

            await axiosInstance.put('/api/admin-settings', payload);
            await onSaved?.();
            setClearApiKey(false);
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
        <>
            <form
                id={FORM_ID}
                onSubmit={handleSubmit}
                className="space-y-12"
                data-testid="assistant-settings-form"
            >
                <SettingsSection
                    title={t('admin.assistant.title')}
                    description={t('admin.assistant.description')}
                    actions={
                        <SettingsSaveButton
                            formId={FORM_ID}
                            processing={processing}
                            recentlySuccessful={recentlySuccessful}
                            testId="save-assistant-settings"
                            hidden={!canEdit}
                        />
                    }
                >
                    <ToggleRow
                        id="assistant_enabled"
                        name="assistant_enabled"
                        label={t('admin.assistant.enabled')}
                        description={t('admin.assistant.enabled_hint')}
                        checked={enabled}
                        onCheckedChange={setEnabled}
                        disabled={disabled}
                        error={errors.assistant_enabled}
                        testId="assistant-enabled"
                    />

                    <SettingsRow
                        label={t('admin.assistant.mode')}
                        htmlFor="assistant_mode"
                        description={t('admin.assistant.mode_hint')}
                        error={errors.assistant_mode}
                    >
                        <Select
                            value={mode}
                            onValueChange={(value) =>
                                setMode(value as AssistantMode)
                            }
                            disabled={disabled}
                        >
                            <SelectTrigger
                                id="assistant_mode"
                                data-testid="assistant-mode"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {MODES.map((value) => (
                                    <SelectItem key={value} value={value}>
                                        {t(`admin.assistant.modes.${value}`)}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <input
                            type="hidden"
                            name="assistant_mode"
                            value={mode}
                        />
                    </SettingsRow>
                </SettingsSection>

                {isLlm && (
                    <SettingsSection
                        title={t('admin.assistant.provider_title')}
                        description={t('admin.assistant.provider_description')}
                    >
                        <div data-testid="assistant-provider-fields">
                            <SettingsRow
                                label={t('admin.assistant.base_url')}
                                htmlFor="assistant_base_url"
                                description={t('admin.assistant.base_url_hint')}
                                error={errors.assistant_base_url}
                            >
                                <Input
                                    id="assistant_base_url"
                                    name="assistant_base_url"
                                    type="url"
                                    defaultValue={
                                        settings?.assistant_base_url ?? ''
                                    }
                                    placeholder={t(
                                        'admin.assistant.base_url_placeholder',
                                    )}
                                    disabled={disabled}
                                />
                            </SettingsRow>
                            <SettingsRow
                                label={t('admin.assistant.model')}
                                htmlFor="assistant_model"
                                description={t('admin.assistant.model_hint')}
                                error={errors.assistant_model}
                            >
                                <Input
                                    id="assistant_model"
                                    name="assistant_model"
                                    defaultValue={
                                        settings?.assistant_model ?? ''
                                    }
                                    placeholder={t(
                                        'admin.assistant.model_placeholder',
                                    )}
                                    disabled={disabled}
                                />
                            </SettingsRow>
                            <AssistantApiKeyField
                                status={settings?.assistant_api_key}
                                clearRequested={clearApiKey}
                                onClearRequestedChange={setClearApiKey}
                                error={errors.assistant_api_key}
                                disabled={disabled}
                            />
                            <NumberRow
                                id="assistant_timeout_connect"
                                label={t('admin.assistant.timeout_connect')}
                                description={t(
                                    'admin.assistant.timeout_connect_hint',
                                )}
                                defaultValue={
                                    settings?.assistant_timeout_connect ?? 5
                                }
                                min={1}
                                max={120}
                                disabled={disabled}
                                error={errors.assistant_timeout_connect}
                            />
                            <NumberRow
                                id="assistant_timeout_total"
                                label={t('admin.assistant.timeout_total')}
                                description={t(
                                    'admin.assistant.timeout_total_hint',
                                )}
                                defaultValue={
                                    settings?.assistant_timeout_total ?? 90
                                }
                                min={1}
                                max={600}
                                disabled={disabled}
                                error={errors.assistant_timeout_total}
                            />
                            <ToggleRow
                                id="assistant_supports_tools"
                                name="assistant_supports_tools"
                                label={t('admin.assistant.supports_tools')}
                                description={t(
                                    'admin.assistant.supports_tools_hint',
                                )}
                                checked={supportsTools}
                                onCheckedChange={setSupportsTools}
                                disabled={disabled}
                                error={errors.assistant_supports_tools}
                                testId="assistant-supports-tools"
                            />
                            <ToggleRow
                                id="assistant_supports_stream_usage"
                                name="assistant_supports_stream_usage"
                                label={t(
                                    'admin.assistant.supports_stream_usage',
                                )}
                                description={t(
                                    'admin.assistant.supports_stream_usage_hint',
                                )}
                                checked={supportsStreamUsage}
                                onCheckedChange={setSupportsStreamUsage}
                                disabled={disabled}
                                error={errors.assistant_supports_stream_usage}
                                testId="assistant-supports-stream-usage"
                            />
                        </div>
                    </SettingsSection>
                )}

                <SettingsSection
                    title={t('admin.assistant.limits_title')}
                    description={t('admin.assistant.limits_description')}
                >
                    <NumberRow
                        id="assistant_max_context_units"
                        label={t('admin.assistant.max_context')}
                        description={t('admin.assistant.max_context_hint')}
                        defaultValue={
                            settings?.assistant_max_context_units ?? 16000
                        }
                        min={256}
                        max={1000000}
                        disabled={disabled}
                        error={errors.assistant_max_context_units}
                    />
                    <NumberRow
                        id="assistant_max_output_units"
                        label={t('admin.assistant.max_output')}
                        description={t('admin.assistant.max_output_hint')}
                        defaultValue={
                            settings?.assistant_max_output_units ?? 2048
                        }
                        min={1}
                        max={100000}
                        disabled={disabled}
                        error={errors.assistant_max_output_units}
                    />
                    <NumberRow
                        id="assistant_daily_budget_units"
                        label={t('admin.assistant.daily_budget')}
                        description={t('admin.assistant.daily_budget_hint')}
                        defaultValue={
                            settings?.assistant_daily_budget_units ?? 100000
                        }
                        min={0}
                        max={1000000000}
                        disabled={disabled}
                        error={errors.assistant_daily_budget_units}
                    />
                    <ToggleRow
                        id="assistant_pseudonymize_people"
                        name="assistant_pseudonymize_people"
                        label={t('admin.assistant.pseudonymize')}
                        description={t('admin.assistant.pseudonymize_hint')}
                        checked={pseudonymize}
                        onCheckedChange={setPseudonymize}
                        disabled={disabled}
                        error={errors.assistant_pseudonymize_people}
                        testId="assistant-pseudonymize"
                    />
                </SettingsSection>

                <SettingsSection
                    title={t('admin.assistant.pricing_title')}
                    description={t('admin.assistant.pricing_description')}
                >
                    <NumberRow
                        id="assistant_price_input_per_million"
                        label={t('admin.assistant.price_input')}
                        description={t('admin.assistant.price_hint')}
                        defaultValue={
                            settings?.assistant_price_input_per_million ?? ''
                        }
                        min={0}
                        step="any"
                        placeholder={t('admin.assistant.price_placeholder')}
                        disabled={disabled}
                        error={errors.assistant_price_input_per_million}
                    />
                    <NumberRow
                        id="assistant_price_output_per_million"
                        label={t('admin.assistant.price_output')}
                        description={t('admin.assistant.price_hint')}
                        defaultValue={
                            settings?.assistant_price_output_per_million ?? ''
                        }
                        min={0}
                        step="any"
                        placeholder={t('admin.assistant.price_placeholder')}
                        disabled={disabled}
                        error={errors.assistant_price_output_per_million}
                    />
                </SettingsSection>
            </form>
            {isLlm && (
                <div className="mt-12 space-y-12">
                    <AssistantConnectionTestPanel
                        formId={FORM_ID}
                        onSaved={onSaved}
                    />
                </div>
            )}
        </>
    );
}
