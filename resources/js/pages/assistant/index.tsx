import { AssistantChatPanel } from '@/components/assistant/AssistantChatPanel';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import {
    type AssistantAdminUsageResponse,
    type AssistantApiError,
    type AssistantConversation,
    type AssistantStatusResponse,
    createAssistantConversation,
    deleteAssistantConversation,
    getAssistantAdminUsage,
    getAssistantStatus,
    listAssistantConversations,
} from '@/lib/assistant-api';
import { type BreadcrumbItem } from '@/types';
import {
    formatCurrency,
    formatDate,
    formatDateTime,
    formatNumber,
} from '@/utils/formatters';
import {
    AlertTriangle,
    History,
    MessageSquarePlus,
    Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Asisten AI', href: '/assistant' },
];

const ADMIN_USAGE_DAYS = 30;

export default function AssistantPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canUse = can('assistant.use');
    const canAdmin = can('assistant.admin');

    const [status, setStatus] = useState<AssistantStatusResponse | null>(null);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [conversations, setConversations] = useState<AssistantConversation[]>(
        [],
    );
    const [activeUlid, setActiveUlid] = useState<string | null>(null);
    const [pendingDelete, setPendingDelete] =
        useState<AssistantConversation | null>(null);
    const [isDeleting, setIsDeleting] = useState(false);
    const [listError, setListError] = useState<string | null>(null);
    const [historyOpen, setHistoryOpen] = useState(false);

    const refreshConversations = useCallback(async () => {
        try {
            const response = await listAssistantConversations();
            setConversations(response.data);
            setListError(null);
        } catch {
            setListError(t('assistant.errors.load_failed'));
        }
    }, [t]);

    const refreshStatus = useCallback(
        async (signal?: AbortSignal) => {
            try {
                const response = await getAssistantStatus(signal);
                if (!signal?.aborted) {
                    setStatus(response);
                    setStatusError(null);
                }
            } catch {
                if (!signal?.aborted) {
                    setStatusError(t('assistant.errors.generic'));
                }
            }
        },
        [t],
    );

    useEffect(() => {
        if (!canUse) {
            return;
        }

        const controller = new AbortController();

        void refreshStatus(controller.signal);
        void refreshConversations();

        return () => controller.abort();
    }, [canUse, refreshConversations, refreshStatus]);

    const queuedOverdueCount = status?.queued_overdue_count;
    const showQueueAttention =
        canAdmin &&
        typeof queuedOverdueCount === 'number' &&
        queuedOverdueCount > 0;
    const showRemainingBudget =
        status !== null && status.quota.daily_budget_units > 0;

    if (!canUse) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="p-4 md:p-6">
                    <p className="text-sm text-muted-foreground">
                        {t('assistant.page.no_access')}
                    </p>
                </div>
            </AppLayout>
        );
    }

    const handleNew = async () => {
        try {
            const created = await createAssistantConversation();
            setActiveUlid(created.ulid);
            setHistoryOpen(false);
            await refreshConversations();
        } catch (caught) {
            setListError((caught as AssistantApiError).message);
        }
    };

    const confirmDelete = async () => {
        if (pendingDelete === null) {
            return;
        }

        setIsDeleting(true);

        try {
            await deleteAssistantConversation(pendingDelete.ulid);
            if (activeUlid === pendingDelete.ulid) {
                setActiveUlid(null);
            }
            setPendingDelete(null);
            await refreshConversations();
        } catch {
            setListError(t('assistant.errors.generic'));
        } finally {
            setIsDeleting(false);
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Helmet>
                <title>
                    {t('assistant.page.title')} -{' '}
                    {import.meta.env.VITE_APP_NAME || 'ERP'}
                </title>
            </Helmet>

            <div className="flex min-w-0 flex-1 flex-col gap-4 p-4 max-md:h-[calc(100dvh-4rem-var(--safe-area-top,0px)-var(--safe-area-bottom,0px))] max-md:min-h-[22rem] max-md:gap-2 max-md:overflow-hidden max-md:p-2 md:p-6">
                <div className="flex shrink-0 flex-col gap-1">
                    <h1 className="text-xl font-semibold text-foreground max-md:text-lg">
                        {t('assistant.page.title')}
                    </h1>
                    <p className="text-sm text-muted-foreground max-md:hidden">
                        {t('assistant.page.description')}
                    </p>
                    {showRemainingBudget && status !== null && (
                        <p
                            className="text-xs text-muted-foreground"
                            data-testid="assistant-remaining-tokens"
                        >
                            {t('assistant.status.remaining_tokens', {
                                remaining: formatNumber(
                                    status.quota.remaining ?? 0,
                                ),
                                total: formatNumber(
                                    status.quota.daily_budget_units,
                                ),
                            })}
                        </p>
                    )}
                </div>

                {statusError && (
                    <p
                        role="alert"
                        className="shrink-0 text-sm text-destructive"
                    >
                        {statusError}
                    </p>
                )}

                {showQueueAttention && (
                    <Alert
                        className="shrink-0 border-warning bg-warning-soft text-foreground"
                        data-testid="assistant-queue-attention"
                    >
                        <AlertTriangle className="text-warning" />
                        <AlertTitle>
                            {t('assistant.status.queue_attention_title')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('assistant.status.queue_attention', {
                                count: formatNumber(queuedOverdueCount ?? 0),
                            })}
                        </AlertDescription>
                    </Alert>
                )}

                <Tabs
                    defaultValue="chat"
                    className="flex min-h-0 flex-1 flex-col gap-4 max-md:gap-2"
                >
                    <TabsList className="w-fit max-w-full overflow-x-auto">
                        <TabsTrigger value="chat">
                            {t('assistant.page.tab_chat')}
                        </TabsTrigger>
                        {canAdmin && (
                            <TabsTrigger
                                value="usage"
                                data-testid="assistant-tab-usage"
                            >
                                {t('assistant.page.tab_usage')}
                            </TabsTrigger>
                        )}
                    </TabsList>

                    <TabsContent
                        value="chat"
                        className="mt-0 flex min-h-0 flex-1 flex-col overflow-hidden"
                    >
                        {status === null ? null : status.mode === 'off' ||
                          !status.enabled ? (
                            <p className="text-sm text-muted-foreground">
                                {t('assistant.page.disabled')}
                            </p>
                        ) : (
                            <div className="flex min-h-0 min-w-0 flex-1 flex-col gap-2 md:gap-4">
                                <div
                                    className="flex min-h-11 shrink-0 items-center justify-between gap-2 md:hidden"
                                    data-testid="assistant-mobile-toolbar"
                                >
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="min-h-11 min-w-0 flex-1 justify-start"
                                        onClick={() => setHistoryOpen(true)}
                                        aria-label={t(
                                            'assistant.ui.open_history',
                                        )}
                                        data-testid="assistant-mobile-history"
                                    >
                                        <History className="size-4 shrink-0" />
                                        <span className="truncate">
                                            {t('assistant.page.history')}
                                        </span>
                                        {conversations.length > 0 && (
                                            <span className="shrink-0 text-xs text-muted-foreground">
                                                ({conversations.length})
                                            </span>
                                        )}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="outline"
                                        className="size-11 shrink-0"
                                        onClick={() => void handleNew()}
                                        aria-label={t('assistant.page.new')}
                                        data-testid="assistant-mobile-new-conversation"
                                    >
                                        <MessageSquarePlus className="size-4" />
                                    </Button>
                                </div>

                                <div className="grid min-h-0 flex-1 grid-cols-1 gap-4 max-md:grid-rows-[minmax(0,1fr)] md:grid-cols-[18rem_1fr]">
                                    <Card className="hidden min-h-0 flex-col md:flex">
                                        <CardHeader className="shrink-0 flex-row items-center justify-between gap-2 space-y-0">
                                            <CardTitle className="text-sm">
                                                {t('assistant.page.history')}
                                            </CardTitle>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="max-md:min-h-11"
                                                onClick={() => void handleNew()}
                                                data-testid="assistant-new-conversation"
                                            >
                                                <MessageSquarePlus className="size-4" />
                                                {t('assistant.page.new')}
                                            </Button>
                                        </CardHeader>
                                        <CardContent className="flex min-h-0 flex-1 flex-col p-0">
                                            <ConversationList
                                                conversations={conversations}
                                                activeUlid={activeUlid}
                                                listError={listError}
                                                onSelect={setActiveUlid}
                                                onDelete={setPendingDelete}
                                                scrollClassName="max-h-[60vh] min-h-0 flex-1 md:max-h-full"
                                            />
                                        </CardContent>
                                    </Card>

                                    <Card className="flex min-h-0 min-w-0 flex-col overflow-hidden max-md:gap-0 max-md:py-0">
                                        <CardContent className="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden p-4 max-md:gap-2 max-md:p-3">
                                            <AssistantChatPanel
                                                status={status}
                                                conversationUlid={activeUlid}
                                                onConversationCreated={
                                                    setActiveUlid
                                                }
                                                onTurnSettled={() => {
                                                    void refreshConversations();
                                                    void refreshStatus();
                                                }}
                                            />
                                        </CardContent>
                                    </Card>
                                </div>

                                <Sheet
                                    open={historyOpen}
                                    onOpenChange={setHistoryOpen}
                                >
                                    <SheetContent
                                        side="left"
                                        className="flex h-dvh max-h-dvh w-[85vw] max-w-xs flex-col gap-0 overflow-hidden p-0"
                                        data-testid="assistant-mobile-history-sheet"
                                    >
                                        <SheetHeader className="shrink-0 border-b border-border p-4 pr-12">
                                            <SheetTitle>
                                                {t('assistant.page.history')}
                                            </SheetTitle>
                                            <SheetDescription className="sr-only">
                                                {t(
                                                    'assistant.ui.history_sheet_description',
                                                )}
                                            </SheetDescription>
                                        </SheetHeader>
                                        <div className="shrink-0 border-b border-border p-3">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="min-h-11 w-full justify-start"
                                                onClick={() => void handleNew()}
                                                data-testid="assistant-sheet-new-conversation"
                                            >
                                                <MessageSquarePlus className="size-4" />
                                                {t('assistant.page.new')}
                                            </Button>
                                        </div>
                                        <div className="flex min-h-0 flex-1 flex-col overflow-hidden">
                                            <ConversationList
                                                conversations={conversations}
                                                activeUlid={activeUlid}
                                                listError={listError}
                                                onSelect={(ulid) => {
                                                    setActiveUlid(ulid);
                                                    setHistoryOpen(false);
                                                }}
                                                onDelete={(conversation) => {
                                                    setHistoryOpen(false);
                                                    setPendingDelete(
                                                        conversation,
                                                    );
                                                }}
                                                scrollClassName="min-h-0 flex-1"
                                            />
                                        </div>
                                    </SheetContent>
                                </Sheet>
                            </div>
                        )}
                    </TabsContent>

                    {canAdmin && (
                        <TabsContent
                            value="usage"
                            className="mt-0 min-h-0 flex-1 overflow-y-auto"
                        >
                            <AssistantUsagePanel />
                        </TabsContent>
                    )}
                </Tabs>
            </div>

            <DeleteConfirmationDialog<AssistantConversation>
                open={pendingDelete !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPendingDelete(null);
                    }
                }}
                item={pendingDelete}
                onConfirm={() => void confirmDelete()}
                isLoading={isDeleting}
                title={t('assistant.page.delete_title')}
                getDeleteMessage={() => t('assistant.page.delete_message')}
            />
        </AppLayout>
    );
}

/**
 * Ringkasan pemakaian untuk `assistant.admin`. Hanya metadata (angka, tool, biaya);
 * isi percakapan tidak pernah ditampilkan (docs/ai-assistant-design.md §6.6).
 */
function AssistantUsagePanel() {
    const { t } = useTranslation();
    const [usage, setUsage] = useState<AssistantAdminUsageResponse | null>(
        null,
    );
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();

        getAssistantAdminUsage(ADMIN_USAGE_DAYS, controller.signal)
            .then((response) => {
                if (!controller.signal.aborted) {
                    setUsage(response);
                }
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setError(t('assistant.errors.generic'));
                }
            });

        return () => controller.abort();
    }, [t]);

    if (error) {
        return (
            <p role="alert" className="text-sm text-destructive">
                {error}
            </p>
        );
    }

    if (usage === null) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('assistant.chat.loading')}
            </p>
        );
    }

    const estimatedCost =
        usage.totals.estimated_cost === null
            ? '-'
            : formatCurrency(usage.totals.estimated_cost);

    return (
        <div className="flex flex-col gap-4" data-testid="assistant-usage">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <StatCard
                    label={t('assistant.usage.requests')}
                    value={formatNumber(usage.totals.requests)}
                />
                <StatCard
                    label={t('assistant.usage.tokens_in')}
                    value={formatNumber(usage.totals.tokens_in)}
                />
                <StatCard
                    label={t('assistant.usage.tokens_out')}
                    value={formatNumber(usage.totals.tokens_out)}
                />
                <StatCard
                    label={t('assistant.usage.estimated_cost')}
                    value={estimatedCost}
                />
            </div>

            <Card className="min-w-0">
                <CardHeader>
                    <CardTitle className="text-sm">
                        {t('assistant.usage.daily_title', {
                            days: String(usage.range.days),
                        })}
                    </CardTitle>
                </CardHeader>
                <CardContent className="min-w-0 p-0">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('assistant.usage.date')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('assistant.usage.requests')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('assistant.usage.tokens_in')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('assistant.usage.tokens_out')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {usage.daily.map((row) => (
                                <TableRow key={row.date}>
                                    <TableCell>
                                        {formatDate(row.date)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatNumber(row.requests)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatNumber(row.tokens_in)}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {formatNumber(row.tokens_out)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>

            <Card className="min-w-0">
                <CardHeader>
                    <CardTitle className="text-sm">
                        {t('assistant.usage.tools_title')}
                    </CardTitle>
                </CardHeader>
                <CardContent className="min-w-0 p-0">
                    {usage.tools.length === 0 ? (
                        <p className="px-4 pb-4 text-sm text-muted-foreground">
                            {t('assistant.usage.no_tools')}
                        </p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('assistant.usage.tool')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('assistant.usage.total')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('assistant.usage.ok')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('assistant.usage.denied')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('assistant.usage.error')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('assistant.usage.avg_duration')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {usage.tools.map((tool) => (
                                    <TableRow key={tool.tool}>
                                        <TableCell className="font-mono text-xs">
                                            {tool.tool}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {formatNumber(tool.total)}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {formatNumber(tool.ok)}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Badge
                                                variant={
                                                    tool.denied > 0
                                                        ? 'warning'
                                                        : 'secondary'
                                                }
                                            >
                                                {formatNumber(tool.denied)}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {formatNumber(tool.error)}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {tool.avg_duration_ms === null
                                                ? '-'
                                                : `${formatNumber(tool.avg_duration_ms)} ms`}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}

function ConversationList({
    conversations,
    activeUlid,
    listError,
    onSelect,
    onDelete,
    scrollClassName,
}: {
    conversations: AssistantConversation[];
    activeUlid: string | null;
    listError: string | null;
    onSelect: (ulid: string) => void;
    onDelete: (conversation: AssistantConversation) => void;
    scrollClassName: string;
}) {
    const { t } = useTranslation();

    return (
        <>
            {listError && (
                <p role="alert" className="px-4 pb-2 text-sm text-destructive">
                    {listError}
                </p>
            )}
            <ScrollArea className={scrollClassName}>
                {conversations.length === 0 ? (
                    <p className="px-4 py-6 text-sm text-muted-foreground">
                        {t('assistant.page.no_history')}
                    </p>
                ) : (
                    <ul
                        className="flex flex-col divide-y divide-border"
                        data-testid="assistant-conversation-list"
                    >
                        {conversations.map((conversation) => (
                            <li
                                key={conversation.ulid}
                                className="flex items-center gap-2 px-3 py-2"
                            >
                                <Button
                                    type="button"
                                    variant={
                                        activeUlid === conversation.ulid
                                            ? 'secondary'
                                            : 'ghost'
                                    }
                                    onClick={() => onSelect(conversation.ulid)}
                                    aria-current={
                                        activeUlid === conversation.ulid
                                            ? 'true'
                                            : undefined
                                    }
                                    className="h-auto min-h-11 min-w-0 flex-1 flex-col items-start gap-0 px-2 py-1 text-left whitespace-normal"
                                >
                                    <span className="block w-full min-w-0 flex-1 truncate text-sm font-medium text-foreground">
                                        {conversation.title ??
                                            t('assistant.page.untitled')}
                                    </span>
                                    <span className="block w-full text-xs font-normal text-muted-foreground">
                                        {conversation.last_message_at
                                            ? formatDateTime(
                                                  conversation.last_message_at,
                                              )
                                            : formatDate(
                                                  conversation.created_at,
                                              )}
                                    </span>
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="shrink-0 max-md:h-11 max-md:w-11"
                                    aria-label={t('assistant.page.delete')}
                                    onClick={() => onDelete(conversation)}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </ScrollArea>
        </>
    );
}

function StatCard({ label, value }: { label: string; value: string }) {
    return (
        <Card>
            <CardContent className="flex flex-col gap-1 p-4">
                <span className="text-xs text-muted-foreground">{label}</span>
                <span className="text-lg font-semibold break-words text-foreground">
                    {value}
                </span>
            </CardContent>
        </Card>
    );
}
