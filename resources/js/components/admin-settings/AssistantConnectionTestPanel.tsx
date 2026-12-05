import { SettingsRow, SettingsSection } from '@/components/common/settings';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { assistantErrorMessageKey } from '@/lib/assistant-test-messages';
import axiosInstance from '@/lib/axios';
import { Loader2 } from 'lucide-react';
import { useState } from 'react';

export interface AssistantConnectionTestResponse {
    ok: boolean;
    status: 'ok' | 'no_tool_support' | 'failed';
    supports_tools: boolean;
    latency_ms: number;
    error_code: string | null;
    model: string | null;
    message?: string;
}

export interface AssistantChatTestResponse {
    ok: boolean;
    reply: string | null;
    model: string | null;
    latency_ms: number;
    finish_reason: string | null;
    usage: { input_tokens: number; output_tokens: number } | null;
    error_code: string | null;
    message?: string;
}

export interface AssistantFormValues {
    assistant_base_url: string | null;
    assistant_model: string | null;
    assistant_api_key: string | null;
}

export function readAssistantFormValues(formId: string): AssistantFormValues {
    const form = document.getElementById(formId);
    if (!(form instanceof HTMLFormElement)) {
        return {
            assistant_base_url: null,
            assistant_model: null,
            assistant_api_key: null,
        };
    }

    const data = new FormData(form);
    const read = (key: string): string | null => {
        const value = data.get(key);

        return typeof value === 'string' && value.trim() !== ''
            ? value.trim()
            : null;
    };

    return {
        assistant_base_url: read('assistant_base_url'),
        assistant_model: read('assistant_model'),
        assistant_api_key: read('assistant_api_key'),
    };
}

function toOverridePayload(values: AssistantFormValues) {
    return {
        base_url: values.assistant_base_url,
        model: values.assistant_model,
        assistant_api_key: values.assistant_api_key,
    };
}

function errorCodeOf(error: unknown): string | null {
    const data = (error as { response?: { data?: unknown } })?.response?.data;
    if (data && typeof data === 'object') {
        const code = (data as { error_code?: unknown }).error_code;

        return typeof code === 'string' ? code : null;
    }

    return null;
}

export function AssistantConnectionTestPanel({
    formId,
    onSaved,
}: Readonly<{
    formId: string;
    onSaved?: () => Promise<void> | void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canEdit = can('admin_setting.edit');

    const [connTesting, setConnTesting] = useState(false);
    const [connResult, setConnResult] =
        useState<AssistantConnectionTestResponse | null>(null);
    const [connErrorCode, setConnErrorCode] = useState<string | null>(null);

    const [prompt, setPrompt] = useState('');
    const [chatSending, setChatSending] = useState(false);
    const [chatResult, setChatResult] =
        useState<AssistantChatTestResponse | null>(null);
    const [chatErrorCode, setChatErrorCode] = useState<string | null>(null);

    const handleTestConnection = async () => {
        setConnTesting(true);
        setConnResult(null);
        setConnErrorCode(null);

        let succeeded = false;
        try {
            const response =
                await axiosInstance.post<AssistantConnectionTestResponse>(
                    '/api/admin-settings/test-assistant',
                    toOverridePayload(readAssistantFormValues(formId)),
                );
            setConnResult(response.data);
            succeeded = response.data.ok;
        } catch (error: unknown) {
            setConnErrorCode(
                errorCodeOf(error) ?? 'assistant.connection_error',
            );
        } finally {
            setConnTesting(false);
        }

        if (succeeded) {
            void onSaved?.();
        }
    };

    const handleChatSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        const trimmed = prompt.trim();
        if (trimmed === '' || chatSending) {
            return;
        }

        setChatSending(true);
        setChatResult(null);
        setChatErrorCode(null);

        try {
            const response =
                await axiosInstance.post<AssistantChatTestResponse>(
                    '/api/admin-settings/test-assistant-chat',
                    {
                        prompt: trimmed,
                        ...toOverridePayload(readAssistantFormValues(formId)),
                    },
                );
            setChatResult(response.data);
        } catch (error: unknown) {
            const code = errorCodeOf(error);
            setChatErrorCode(code ?? 'assistant.connection_error');
        } finally {
            setChatSending(false);
        }
    };

    const connError =
        connErrorCode ??
        (connResult && !connResult.ok ? connResult.error_code : null);
    const chatError =
        chatErrorCode ??
        (chatResult && !chatResult.ok ? chatResult.error_code : null);

    return (
        <>
            <SettingsSection
                title={t('admin.assistant.test_connection_title')}
                description={t('admin.assistant.test_connection_description')}
            >
                <SettingsRow
                    label={t('admin.assistant.test_connection_action_label')}
                >
                    <Button
                        type="button"
                        variant="secondary"
                        disabled={!canEdit || connTesting}
                        onClick={handleTestConnection}
                        data-testid="assistant-test-connection-button"
                    >
                        {connTesting ? (
                            <Loader2 className="animate-spin" />
                        ) : null}
                        {connTesting
                            ? t('admin.assistant.test_connection_testing')
                            : t('admin.assistant.test_connection_button')}
                    </Button>
                </SettingsRow>

                {(connResult || connError) && (
                    <div
                        data-testid="assistant-test-connection-result"
                        className="rounded-lg border border-border bg-muted/50 p-4 text-sm"
                    >
                        {connResult?.ok ? (
                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant="success">
                                        {t(
                                            'admin.assistant.test_connection_success',
                                        )}
                                    </Badge>
                                    <span className="text-muted-foreground">
                                        {t(
                                            'admin.assistant.test_result_latency',
                                        )}
                                        : {connResult.latency_ms} ms
                                    </span>
                                </div>
                                <p className="text-muted-foreground">
                                    {t('admin.assistant.test_result_model')}:{' '}
                                    <span className="break-all text-foreground">
                                        {connResult.model ?? '—'}
                                    </span>
                                </p>
                                <p className="text-muted-foreground">
                                    {t('admin.assistant.test_result_tools')}:{' '}
                                    <Badge
                                        variant={
                                            connResult.supports_tools
                                                ? 'success'
                                                : 'warning'
                                        }
                                    >
                                        {connResult.supports_tools
                                            ? t(
                                                  'admin.assistant.test_result_tools_supported',
                                              )
                                            : t(
                                                  'admin.assistant.test_result_tools_unsupported',
                                              )}
                                    </Badge>
                                </p>
                            </div>
                        ) : (
                            <Alert
                                variant="destructive"
                                data-testid="assistant-test-connection-error"
                            >
                                <AlertTitle>
                                    {t(
                                        'admin.assistant.test_connection_failed',
                                    )}
                                </AlertTitle>
                                <AlertDescription>
                                    {t(assistantErrorMessageKey(connError))}
                                </AlertDescription>
                            </Alert>
                        )}
                    </div>
                )}
            </SettingsSection>

            <SettingsSection
                title={t('admin.assistant.test_chat_title')}
                description={t('admin.assistant.test_chat_description')}
            >
                <form
                    onSubmit={handleChatSubmit}
                    className="space-y-3"
                    data-testid="assistant-test-chat-form"
                >
                    <SettingsRow
                        label={t('admin.assistant.test_chat_prompt')}
                        htmlFor="assistant_test_chat_prompt"
                    >
                        <Textarea
                            id="assistant_test_chat_prompt"
                            name="prompt"
                            rows={3}
                            maxLength={500}
                            value={prompt}
                            onChange={(e) => setPrompt(e.target.value)}
                            placeholder={t(
                                'admin.assistant.test_chat_prompt_placeholder',
                            )}
                            disabled={!canEdit || chatSending}
                            data-testid="assistant-test-chat-prompt"
                        />
                    </SettingsRow>
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            variant="secondary"
                            disabled={
                                !canEdit || chatSending || prompt.trim() === ''
                            }
                            data-testid="assistant-test-chat-submit"
                        >
                            {chatSending ? (
                                <Loader2 className="animate-spin" />
                            ) : null}
                            {chatSending
                                ? t('admin.assistant.test_chat_sending')
                                : t('admin.assistant.test_chat_submit')}
                        </Button>
                    </div>
                </form>

                {(chatResult || chatError) && (
                    <div
                        data-testid="assistant-test-chat-result"
                        className="rounded-lg border border-border bg-muted/50 p-4 text-sm"
                    >
                        {chatResult?.ok ? (
                            <div className="space-y-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant="success">
                                        {t('admin.assistant.test_chat_success')}
                                    </Badge>
                                    <Badge variant="outline">
                                        {t(
                                            'admin.assistant.test_result_latency',
                                        )}
                                        : {chatResult.latency_ms} ms
                                    </Badge>
                                    {chatResult.model && (
                                        <Badge
                                            variant="outline"
                                            className="max-w-full break-all"
                                        >
                                            {t(
                                                'admin.assistant.test_result_model',
                                            )}
                                            : {chatResult.model}
                                        </Badge>
                                    )}
                                    {chatResult.usage && (
                                        <Badge variant="outline">
                                            {t(
                                                'admin.assistant.test_result_usage',
                                            )}
                                            :{' '}
                                            {t(
                                                'admin.assistant.test_result_usage_value',
                                                {
                                                    input: String(
                                                        chatResult.usage
                                                            .input_tokens,
                                                    ),
                                                    output: String(
                                                        chatResult.usage
                                                            .output_tokens,
                                                    ),
                                                },
                                            )}
                                        </Badge>
                                    )}
                                </div>
                                <div className="space-y-1">
                                    <p className="font-medium text-foreground">
                                        {t('admin.assistant.test_result_reply')}
                                    </p>
                                    <p className="break-words whitespace-pre-wrap text-foreground">
                                        {chatResult.reply}
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <Alert
                                variant="destructive"
                                data-testid="assistant-test-chat-error"
                            >
                                <AlertTitle>
                                    {t('admin.assistant.test_chat_failed')}
                                </AlertTitle>
                                <AlertDescription>
                                    {t(assistantErrorMessageKey(chatError))}
                                </AlertDescription>
                            </Alert>
                        )}
                    </div>
                )}
            </SettingsSection>
        </>
    );
}
