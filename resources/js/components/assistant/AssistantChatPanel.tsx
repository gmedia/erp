import { AssistantGuidePanel } from '@/components/assistant/AssistantGuidePanel';
import { AssistantMarkdown } from '@/components/assistant/AssistantMarkdown';
import { DraftActionCard } from '@/components/assistant/DraftActionCard';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import {
    type AssistantApiError,
    type AssistantMessage,
    type AssistantStatusResponse,
    type AssistantStreamEvent,
    cancelAssistantMessage,
    createAssistantConversation,
    getAssistantConversation,
    sendAssistantMessage,
    streamAssistantMessage,
    submitAssistantFeedback,
} from '@/lib/assistant-api';
import {
    COMPOSER_MAX_MESSAGE_LENGTH,
    shouldShowComposerCharCounter,
    shouldSubmitComposerOnEnter,
} from '@/lib/assistant-composer';
import {
    type DraftActionItem,
    parseAssistantDraftAction,
} from '@/lib/assistant-draft-prefill';
import { assistantErrorMessageKey } from '@/lib/assistant-error';
import type { AssistantPageContext } from '@/lib/assistant-page-context';
import { cn } from '@/lib/utils';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { Send, Square, ThumbsDown, ThumbsUp } from 'lucide-react';
import {
    type FormEvent,
    type KeyboardEvent,
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';

interface AssistantChatPanelProps {
    status: AssistantStatusResponse;
    /** Percakapan aktif (ULID). `null` berarti belum ada yang dipilih. */
    conversationUlid: string | null;
    /** Dipanggil saat percakapan baru dibuat agar induk bisa menyegarkan daftar. */
    onConversationCreated?: (conversationUlid: string) => void;
    /** Dipanggil setelah tautan dalam jawaban/panduan diklik. */
    onNavigate?: () => void;
    /** Dipanggil setelah giliran selesai agar daftar riwayat ikut diperbarui. */
    onTurnSettled?: () => void;
    /** Konteks halaman yang ikut dikirim; tanpa nilai, konteks tersimpan dipakai. */
    pageContext?: AssistantPageContext | null;
    /** Pertanyaan yang dikirim otomatis, sekali untuk setiap `nonce`. */
    initialPrompt?: { text: string; nonce: string } | null;
}

type PendingState = 'idle' | 'sending' | 'streaming';

/** Pesan lokal setelah digabung dengan hasil stream. */
interface ChatMessage extends AssistantMessage {
    /** Teks yang dibangun dari event `delta` selama stream berjalan. */
    liveText?: string;
}

/** Teks yang sedang ditampilkan untuk satu pesan: hasil akhir atau delta berjalan. */
function displayText(message: ChatMessage): string {
    if (message.content !== null && message.content !== '') {
        return message.content;
    }

    return message.liveText ?? '';
}

function appendDeltas(events: AssistantStreamEvent[]): string {
    return events
        .filter((event) => event.type === 'delta')
        .map((event) =>
            typeof event.data.text === 'string' ? event.data.text : '',
        )
        .join('');
}

export function AssistantChatPanel({
    status,
    conversationUlid,
    onConversationCreated,
    onNavigate,
    onTurnSettled,
    pageContext,
    initialPrompt,
}: AssistantChatPanelProps) {
    const { t } = useTranslation();

    if (status.mode === 'guide_only') {
        return <AssistantGuidePanel onNavigate={onNavigate} />;
    }

    return (
        <LlmChatPanel
            status={status}
            conversationUlid={conversationUlid}
            onConversationCreated={onConversationCreated}
            onNavigate={onNavigate}
            onTurnSettled={onTurnSettled}
            pageContext={pageContext}
            initialPrompt={initialPrompt}
            emptyLabel={t('assistant.chat.empty')}
        />
    );
}

interface LlmChatPanelProps extends AssistantChatPanelProps {
    emptyLabel: string;
}

function LlmChatPanel({
    status,
    conversationUlid,
    onConversationCreated,
    onNavigate,
    onTurnSettled,
    pageContext,
    initialPrompt,
    emptyLabel,
}: LlmChatPanelProps) {
    const { t, locale } = useTranslation();
    const isMobile = useIsMobile();
    const [messages, setMessages] = useState<ChatMessage[]>([]);
    const [draft, setDraft] = useState('');
    const [pending, setPending] = useState<PendingState>('idle');
    const [activeMessageUlid, setActiveMessageUlid] = useState<string | null>(
        null,
    );
    const [error, setError] = useState<string | null>(null);
    const [quotaExceeded, setQuotaExceeded] = useState(status.quota.exceeded);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [isLoadingHistory, setIsLoadingHistory] = useState(false);
    const [feedbackByMessage, setFeedbackByMessage] = useState<
        Record<string, 1 | -1>
    >({});

    // Satu controller per siklus hidup: diganti saat ganti percakapan, dibatalkan saat unmount.
    const streamAbortRef = useRef<AbortController | null>(null);
    const historyAbortRef = useRef<AbortController | null>(null);
    const conversationRef = useRef<string | null>(conversationUlid);
    const scrollRef = useRef<HTMLDivElement | null>(null);

    const stopStream = useCallback(() => {
        streamAbortRef.current?.abort();
        streamAbortRef.current = null;
    }, []);

    // Ganti percakapan: hentikan polling lama, lalu muat riwayat baru.
    useEffect(() => {
        // Percakapan baru yang dibuat dari dalam panel sudah memegang pesannya
        // sendiri; jangan dikosongkan lagi saat induk menyinkronkan ULID-nya.
        if (
            conversationUlid !== null &&
            conversationUlid === conversationRef.current
        ) {
            return;
        }

        conversationRef.current = conversationUlid;
        stopStream();
        historyAbortRef.current?.abort();
        setMessages([]);
        setActiveMessageUlid(null);
        setPending('idle');
        setError(null);
        setLoadError(null);

        if (conversationUlid === null) {
            return;
        }

        const controller = new AbortController();
        historyAbortRef.current = controller;
        setIsLoadingHistory(true);

        getAssistantConversation(conversationUlid, controller.signal)
            .then((response) => {
                if (controller.signal.aborted) {
                    return;
                }
                setMessages(response.messages);
            })
            .catch(() => {
                if (controller.signal.aborted) {
                    return;
                }
                setLoadError(t('assistant.errors.load_failed'));
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setIsLoadingHistory(false);
                }
            });

        return () => controller.abort();
        // `t` stabil per locale; percakapan adalah pemicu utama.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [conversationUlid, stopStream]);

    // Batalkan polling saat unmount.
    useEffect(() => {
        return () => {
            streamAbortRef.current?.abort();
            historyAbortRef.current?.abort();
        };
    }, []);

    // Tetap di dasar saat pesan baru atau reflow tinggi (mis. font) selama pengguna belum menggulir ke atas.
    const isPinnedToBottomRef = useRef(true);
    const contentRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        const node = scrollRef.current;
        if (!node) {
            return;
        }
        const onScroll = () => {
            isPinnedToBottomRef.current =
                node.scrollHeight - node.scrollTop - node.clientHeight < 32;
        };
        node.addEventListener('scroll', onScroll, { passive: true });
        return () => node.removeEventListener('scroll', onScroll);
    }, []);

    useEffect(() => {
        isPinnedToBottomRef.current = true;
        const scrollToEnd = () => {
            const node = scrollRef.current;
            if (node && isPinnedToBottomRef.current) {
                node.scrollTop = node.scrollHeight;
            }
        };

        scrollToEnd();
        const rafId = window.requestAnimationFrame(scrollToEnd);

        const target = contentRef.current;
        let observer: ResizeObserver | null = null;
        if (target && typeof ResizeObserver !== 'undefined') {
            observer = new ResizeObserver(() => scrollToEnd());
            observer.observe(target);
        }

        return () => {
            window.cancelAnimationFrame(rafId);
            observer?.disconnect();
        };
    }, [messages]);

    /**
     * Ikuti stream satu pesan asisten sampai terminal. `streamAssistantMessage`
     * memilih SSE dan otomatis beralih ke polling JSON bila SSE tidak tersedia.
     * Saat selesai, `draft_actions` diambil dari percakapan tersimpan.
     */
    const followStream = useCallback(
        (messageUlid: string, conversationAtStart: string) => {
            stopStream();
            const controller = new AbortController();
            streamAbortRef.current = controller;
            let liveText = '';

            const applyEvents = (events: AssistantStreamEvent[]) => {
                liveText += appendDeltas(events);
                setMessages((prev) =>
                    prev.map((message) =>
                        message.ulid === messageUlid
                            ? { ...message, liveText }
                            : message,
                    ),
                );
            };

            streamAssistantMessage(
                messageUlid,
                conversationAtStart,
                {
                    onEvent: (event) => {
                        if (conversationRef.current !== conversationAtStart) {
                            return;
                        }
                        applyEvents([event]);
                    },
                    onFinished: (result) => {
                        if (conversationRef.current !== conversationAtStart) {
                            return;
                        }

                        setMessages((prev) =>
                            prev.map((message) =>
                                message.ulid === messageUlid
                                    ? {
                                          ...message,
                                          status: result.status,
                                          content: result.content,
                                          finish_reason: result.finish_reason,
                                          error_code: result.error_code,
                                          draft_actions: result.draft_actions,
                                      }
                                    : message,
                            ),
                        );
                        setPending('idle');
                        setActiveMessageUlid(null);
                        streamAbortRef.current = null;
                        onTurnSettled?.();
                    },
                },
                controller.signal,
            ).catch((caught: unknown) => {
                if (controller.signal.aborted) {
                    return;
                }

                const apiError = caught as AssistantApiError;
                setPending('idle');
                setActiveMessageUlid(null);
                setError(
                    t(assistantErrorMessageKey(apiError.code, apiError.status)),
                );
            });
        },
        [onTurnSettled, stopStream, t],
    );

    // State `pending` baru terbaca setelah render berikutnya; ref ini mencegah
    // kirim ganda saat kirim otomatis dan Enter terjadi berdekatan.
    const sendingRef = useRef(false);

    const sendText = useCallback(
        async (text: string) => {
            const content = text.trim();

            if (
                content === '' ||
                sendingRef.current ||
                pending !== 'idle' ||
                quotaExceeded
            ) {
                return;
            }

            sendingRef.current = true;
            setError(null);
            setPending('sending');
            setDraft('');

            let targetConversation = conversationRef.current;

            try {
                if (targetConversation === null) {
                    const created =
                        await createAssistantConversation(pageContext);
                    targetConversation = created.ulid;
                    conversationRef.current = created.ulid;
                    onConversationCreated?.(created.ulid);
                }

                const response = await sendAssistantMessage(
                    targetConversation,
                    content,
                    pageContext ?? null,
                );

                if (conversationRef.current !== targetConversation) {
                    return;
                }

                setMessages((prev) => [
                    ...prev,
                    { ...response.user_message },
                    { ...response.assistant_message, liveText: '' },
                ]);
                setActiveMessageUlid(response.message_ulid);
                setPending('streaming');
                followStream(response.message_ulid, targetConversation);
            } catch (caught) {
                const apiError = caught as AssistantApiError;
                setPending('idle');
                setDraft((current) =>
                    current.trim() === '' ? content : current,
                );
                if (apiError.code === 'assistant.quota_exceeded') {
                    setQuotaExceeded(true);
                }
                setError(
                    t(assistantErrorMessageKey(apiError.code, apiError.status)),
                );
            } finally {
                sendingRef.current = false;
            }
        },
        [
            followStream,
            onConversationCreated,
            pageContext,
            pending,
            quotaExceeded,
            t,
        ],
    );

    // Harus dideklarasikan setelah efek ganti percakapan agar reset di sana
    // tidak menimpa status kirim.
    const handledPromptNonceRef = useRef<string | null>(null);

    useEffect(() => {
        if (
            !initialPrompt ||
            handledPromptNonceRef.current === initialPrompt.nonce ||
            status.mode !== 'llm' ||
            quotaExceeded
        ) {
            return;
        }

        handledPromptNonceRef.current = initialPrompt.nonce;
        // Tetap tampil di kolom isian bila pengiriman gagal, agar bisa diulang.
        setDraft(initialPrompt.text);
        void sendText(initialPrompt.text);
    }, [initialPrompt, quotaExceeded, sendText, status.mode]);

    const handleSend = async (event?: FormEvent<HTMLFormElement>) => {
        event?.preventDefault();
        await sendText(draft);
    };

    const handleKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (isBusy || quotaExceeded || draft.trim() === '') {
            return;
        }

        if (
            shouldSubmitComposerOnEnter(
                event.key,
                event.shiftKey,
                event.nativeEvent.isComposing,
                isMobile,
            )
        ) {
            event.preventDefault();
            void handleSend();
        }
    };

    const handleCancel = async () => {
        if (activeMessageUlid === null) {
            return;
        }

        const messageUlid = activeMessageUlid;

        try {
            await cancelAssistantMessage(messageUlid);
        } catch {
            setError(t('assistant.errors.generic'));
            return;
        }

        // Polling berikutnya akan membawa status terminal `cancelled`/`done`.
    };

    const handleFeedback = async (messageUlid: string, rating: 1 | -1) => {
        try {
            await submitAssistantFeedback(messageUlid, rating);
            setFeedbackByMessage((prev) => ({
                ...prev,
                [messageUlid]: rating,
            }));
        } catch {
            setError(t('assistant.errors.generic'));
        }
    };

    const isBusy = pending !== 'idle';
    const canCancel = pending === 'streaming' && activeMessageUlid !== null;

    return (
        <div
            className="flex min-h-0 min-w-0 flex-1 flex-col gap-3 overflow-hidden"
            data-testid="assistant-llm-panel"
        >
            <div className="flex min-w-0 shrink-0 flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground md:min-h-8">
                <span className="min-w-0">{t('assistant.quota.label')}</span>
                <QuotaBadge status={status} quotaExceeded={quotaExceeded} />
            </div>

            {status.quota.budget_warning === true && !quotaExceeded && (
                <Alert
                    className="shrink-0 border-warning bg-warning-soft text-foreground"
                    data-testid="assistant-quota-warning"
                >
                    <AlertDescription>
                        {t('assistant.quota.warning_80', {
                            percent: formatNumberByRegionalSettings(
                                Math.floor(
                                    status.quota.budget_utilization_percent ??
                                        0,
                                ),
                                { locale },
                            ),
                        })}
                    </AlertDescription>
                </Alert>
            )}

            <div
                ref={scrollRef}
                data-slot="scroll-area-viewport"
                className="min-h-0 min-w-0 flex-1 overflow-y-auto rounded-md border border-border"
            >
                <div
                    ref={contentRef}
                    className="flex w-full min-w-0 flex-col gap-3 p-3"
                    data-testid="assistant-message-list"
                >
                    {isLoadingHistory && (
                        <p className="text-sm text-muted-foreground">
                            {t('assistant.chat.loading')}
                        </p>
                    )}

                    {loadError && (
                        <p role="alert" className="text-sm text-destructive">
                            {loadError}
                        </p>
                    )}

                    {!isLoadingHistory &&
                        !loadError &&
                        messages.length === 0 &&
                        conversationUlid === null && (
                            <SuggestedPrompts
                                prompts={status.suggested_prompts}
                                disabled={isBusy || quotaExceeded}
                                onPick={(prompt) => setDraft(prompt)}
                                heading={t('assistant.chat.suggestions')}
                                empty={emptyLabel}
                            />
                        )}

                    {messages.map((message) => (
                        <MessageBubble
                            key={message.ulid}
                            message={message}
                            onNavigate={onNavigate}
                            feedback={feedbackByMessage[message.ulid]}
                            onFeedback={handleFeedback}
                            labels={{
                                user: t('assistant.chat.you'),
                                assistant: t('assistant.chat.assistant'),
                                running: t('assistant.chat.thinking'),
                                cancelled: t('assistant.chat.cancelled'),
                                helpful: t('assistant.feedback.helpful'),
                                notHelpful: t('assistant.feedback.not_helpful'),
                            }}
                        />
                    ))}
                </div>
            </div>

            {error && (
                <p
                    role="alert"
                    className="shrink-0 text-sm text-destructive"
                    data-testid="assistant-error"
                >
                    {error}
                </p>
            )}

            {quotaExceeded && (
                <p className="shrink-0 text-sm text-warning">
                    {t('assistant.errors.quota_exceeded')}
                </p>
            )}

            <form onSubmit={handleSend} className="shrink-0">
                <div
                    className="flex flex-col rounded-xl border border-border bg-card transition-shadow focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/30"
                    data-testid="assistant-composer-box"
                >
                    <Textarea
                        value={draft}
                        onChange={(event) => setDraft(event.target.value)}
                        onKeyDown={handleKeyDown}
                        placeholder={
                            isMobile
                                ? t('assistant.chat.placeholder_mobile')
                                : t('assistant.chat.placeholder')
                        }
                        aria-label={t('assistant.chat.placeholder')}
                        maxLength={COMPOSER_MAX_MESSAGE_LENGTH}
                        rows={1}
                        disabled={quotaExceeded}
                        className="max-h-32 min-h-11 w-full resize-none overflow-y-auto rounded-xl border-0 bg-transparent px-3 py-2.5 text-sm leading-relaxed shadow-none focus-visible:ring-0"
                        data-testid="assistant-chat-input"
                    />
                    <div className="flex items-center justify-between gap-2 px-2.5 pt-1 pb-2">
                        <div className="flex min-w-0 flex-1 items-center gap-2 text-xs text-muted-foreground">
                            {shouldShowComposerCharCounter(draft.length) && (
                                <span
                                    className="shrink-0 tabular-nums"
                                    data-testid="assistant-char-counter"
                                >
                                    {formatNumberByRegionalSettings(
                                        draft.length,
                                        { locale },
                                    )}
                                    {' / '}
                                    {formatNumberByRegionalSettings(
                                        COMPOSER_MAX_MESSAGE_LENGTH,
                                        { locale },
                                    )}
                                </span>
                            )}
                        </div>
                        <div className="flex shrink-0 items-center gap-2">
                            {canCancel ? (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    className="size-11 shrink-0"
                                    onClick={() => void handleCancel()}
                                    aria-label={t('assistant.chat.cancel')}
                                    title={t('assistant.chat.cancel')}
                                    data-testid="assistant-cancel"
                                >
                                    <Square className="size-4" />
                                </Button>
                            ) : (
                                <Button
                                    type="submit"
                                    size="icon"
                                    className="size-11 shrink-0"
                                    disabled={
                                        isBusy ||
                                        quotaExceeded ||
                                        draft.trim() === ''
                                    }
                                    aria-label={t('assistant.chat.send')}
                                    title={t('assistant.chat.send')}
                                    data-testid="assistant-send"
                                >
                                    <Send className="size-4" />
                                </Button>
                            )}
                        </div>
                    </div>
                </div>
            </form>
        </div>
    );
}

function QuotaBadge({
    status,
    quotaExceeded,
}: {
    status: AssistantStatusResponse;
    quotaExceeded: boolean;
}) {
    const { t, locale } = useTranslation();
    const { quota } = status;

    // budget 0 = tanpa batas (AssistantUsageTracker::hasExceededDailyBudget).
    if (quota.daily_budget_units <= 0) {
        return (
            <Badge variant="secondary">{t('assistant.quota.unlimited')}</Badge>
        );
    }

    const formatCount = (value: number) =>
        formatNumberByRegionalSettings(value, { locale });

    return (
        <Badge
            variant={quotaExceeded ? 'destructive' : 'secondary'}
            data-testid="assistant-quota"
        >
            {t('assistant.quota.remaining', {
                remaining: formatCount(quota.remaining ?? 0),
                total: formatCount(quota.daily_budget_units),
            })}
        </Badge>
    );
}

function SuggestedPrompts({
    prompts,
    disabled,
    onPick,
    heading,
    empty,
}: {
    prompts: AssistantStatusResponse['suggested_prompts'];
    disabled: boolean;
    onPick: (prompt: string) => void;
    heading: string;
    empty: string;
}) {
    if (prompts.length === 0) {
        return <p className="text-sm text-muted-foreground">{empty}</p>;
    }

    return (
        <div
            className="flex flex-col gap-2"
            data-testid="assistant-suggestions"
        >
            <p className="text-sm font-medium text-foreground">{heading}</p>
            <div className="flex flex-col gap-2">
                {prompts.map((item) => (
                    <Button
                        key={item.key}
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={disabled}
                        className="h-auto min-h-11 w-full max-w-full items-start justify-start rounded-lg px-3 py-2 text-left text-xs leading-snug font-medium break-words whitespace-normal sm:text-sm"
                        onClick={() => onPick(item.label)}
                    >
                        {item.label}
                    </Button>
                ))}
            </div>
        </div>
    );
}

interface MessageLabels {
    user: string;
    assistant: string;
    running: string;
    cancelled: string;
    helpful: string;
    notHelpful: string;
}

function MessageBubble({
    message,
    onNavigate,
    feedback,
    onFeedback,
    labels,
}: {
    message: ChatMessage;
    onNavigate?: () => void;
    feedback: 1 | -1 | undefined;
    onFeedback: (messageUlid: string, rating: 1 | -1) => void;
    labels: MessageLabels;
}) {
    const { t } = useTranslation();
    const isUser = message.role === 'user';
    const text = displayText(message);
    const isDone = message.status === 'done';
    const isWaiting =
        message.status === 'queued' || message.status === 'running';

    return (
        <div
            className="flex w-full min-w-0 flex-col gap-1"
            data-testid={`assistant-message-${message.role}`}
        >
            <span
                className={cn(
                    'text-xs text-muted-foreground',
                    isUser ? 'self-end' : 'self-start',
                )}
            >
                {isUser ? labels.user : labels.assistant}
            </span>
            <div
                className={cn(
                    'w-fit max-w-[90%] min-w-0 rounded-lg px-3 py-2',
                    isUser ? 'self-end' : 'self-start',
                    isUser
                        ? 'bg-primary text-primary-foreground'
                        : 'border border-border bg-card',
                )}
            >
                {isUser ? (
                    <p className="text-sm break-words whitespace-pre-wrap">
                        {message.content}
                    </p>
                ) : text !== '' ? (
                    <AssistantMarkdown content={text} onNavigate={onNavigate} />
                ) : isWaiting ? (
                    <p className="text-sm text-muted-foreground">
                        {labels.running}
                    </p>
                ) : null}

                {!isUser && message.status === 'cancelled' && (
                    <p className="mt-1 text-xs text-muted-foreground">
                        {labels.cancelled}
                    </p>
                )}
                {!isUser && message.status === 'failed' && (
                    <p className="mt-1 text-xs text-destructive">
                        {t(assistantErrorMessageKey(message.error_code))}
                    </p>
                )}
            </div>

            {!isUser &&
                isDone &&
                (message.draft_actions ?? [])
                    .map(parseAssistantDraftAction)
                    .filter(
                        (action): action is DraftActionItem => action !== null,
                    )
                    .map((action, index) => (
                        <div
                            key={`${message.ulid}-draft-${index}`}
                            className="w-full max-w-[90%]"
                        >
                            <DraftActionCard
                                action={action}
                                onNavigate={onNavigate}
                            />
                        </div>
                    ))}

            {!isUser && isDone && (
                <div className="flex items-center gap-1">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="max-md:h-11 max-md:w-11"
                        aria-label={labels.helpful}
                        aria-pressed={feedback === 1}
                        onClick={() => onFeedback(message.ulid, 1)}
                        data-testid="assistant-feedback-up"
                    >
                        <ThumbsUp className="size-4" />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="max-md:h-11 max-md:w-11"
                        aria-label={labels.notHelpful}
                        aria-pressed={feedback === -1}
                        onClick={() => onFeedback(message.ulid, -1)}
                        data-testid="assistant-feedback-down"
                    >
                        <ThumbsDown className="size-4" />
                    </Button>
                </div>
            )}
        </div>
    );
}

export default AssistantChatPanel;
