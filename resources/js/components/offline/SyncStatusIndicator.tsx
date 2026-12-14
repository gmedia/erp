'use client';

import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { ScrollArea } from '@/components/ui/scroll-area';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useOfflineQueueActions,
    useOfflineQueueStatus,
} from '@/hooks/useOfflineMutation';
import type { QueueRecord } from '@/lib/offline/queue';
import {
    attentionCount,
    describeOperation,
    summarizeSync,
    type AggregateSyncState,
} from '@/lib/offline/sync-status';
import { cn } from '@/lib/utils';
import {
    CircleAlert,
    CloudOff,
    LoaderCircle,
    RefreshCw,
    TriangleAlert,
} from 'lucide-react';
import { useEffect, useState } from 'react';

const STATE_VARIANT: Record<
    AggregateSyncState,
    'neutral' | 'warning' | 'destructive-soft' | 'info' | 'success'
> = {
    idle: 'success',
    pending: 'warning',
    syncing: 'info',
    offline: 'neutral',
    failed: 'destructive-soft',
    conflict: 'destructive-soft',
};

function useOnlineState(): boolean {
    const [online, setOnline] = useState(() =>
        typeof navigator === 'undefined' ? true : navigator.onLine,
    );

    useEffect(() => {
        const up = () => setOnline(true);
        const down = () => setOnline(false);
        window.addEventListener('online', up);
        window.addEventListener('offline', down);

        return () => {
            window.removeEventListener('online', up);
            window.removeEventListener('offline', down);
        };
    }, []);

    return online;
}

function StateIcon({ state }: Readonly<{ state: AggregateSyncState }>) {
    if (state === 'syncing') return <LoaderCircle className="animate-spin" />;
    if (state === 'offline') return <CloudOff />;
    if (state === 'conflict') return <TriangleAlert />;
    if (state === 'failed') return <CircleAlert />;

    return <RefreshCw />;
}

export function SyncStatusIndicator() {
    const { t } = useTranslation();
    const online = useOnlineState();
    const status = useOfflineQueueStatus();
    const { retry, discard } = useOfflineQueueActions();
    const [open, setOpen] = useState(false);
    const [confirming, setConfirming] = useState<QueueRecord | null>(null);

    const summary = summarizeSync(status.records, online);
    const count = attentionCount(summary);
    const label = t(`offline_sync.state.${summary.state}`);

    if (summary.state === 'idle' && count === 0) {
        return null;
    }

    return (
        <>
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <Button
                        variant="ghost"
                        size="sm"
                        aria-label={`${t('offline_sync.title')}: ${label}`}
                        data-testid="sync-status-indicator"
                        data-state-sync={summary.state}
                        className="gap-1.5 px-2"
                    >
                        <StateIcon state={summary.state} />
                        <Badge
                            variant={STATE_VARIANT[summary.state]}
                            className="tabular-nums"
                        >
                            {count > 0 ? count : label}
                        </Badge>
                    </Button>
                </PopoverTrigger>
                <PopoverContent align="end" className="w-96 p-0">
                    <div className="border-b p-3">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-sm font-medium">
                                {t('offline_sync.title')}
                            </p>
                            <Badge variant={STATE_VARIANT[summary.state]}>
                                {label}
                            </Badge>
                        </div>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {t('offline_sync.summary', {
                                pending: String(
                                    summary.pending + summary.syncing,
                                ),
                                syncing: String(summary.syncing),
                                conflict: String(summary.conflict),
                                failed: String(summary.failed),
                            })}
                        </p>
                    </div>
                    {status.records.length === 0 ? (
                        <p className="p-3 text-sm text-muted-foreground">
                            {t('offline_sync.empty')}
                        </p>
                    ) : (
                        <ScrollArea className="max-h-80">
                            <ul className="divide-y">
                                {status.records.map((record) => {
                                    const op = describeOperation(
                                        record.method,
                                        record.url,
                                    );
                                    const actionable =
                                        record.status === 'failed' ||
                                        record.status === 'conflict';

                                    return (
                                        <li
                                            key={record.clientMutationId}
                                            className="space-y-1 p-3"
                                            data-testid="sync-queue-item"
                                            data-status={record.status}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="truncate text-sm font-medium">
                                                    {t(op.operationKey)}
                                                </p>
                                                <Badge
                                                    variant={
                                                        actionable
                                                            ? 'destructive-soft'
                                                            : 'warning'
                                                    }
                                                >
                                                    {t(
                                                        `offline_sync.state.${record.status}`,
                                                    )}
                                                </Badge>
                                            </div>
                                            <p className="text-xs text-muted-foreground">
                                                {t('offline_sync.col.created')}:{' '}
                                                {new Date(
                                                    record.createdAt,
                                                ).toLocaleString()}
                                            </p>
                                            {record.lastError ? (
                                                <p className="truncate text-xs text-destructive">
                                                    {t(
                                                        'offline_sync.col.error',
                                                    )}
                                                    : {record.lastError}
                                                </p>
                                            ) : null}
                                            {actionable ? (
                                                <div className="flex gap-2 pt-1">
                                                    <Button
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() =>
                                                            void retry(
                                                                record.clientMutationId,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'offline_sync.retry',
                                                        )}
                                                    </Button>
                                                    <Button
                                                        size="sm"
                                                        variant="ghost"
                                                        className="text-destructive"
                                                        onClick={() =>
                                                            setConfirming(
                                                                record,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'offline_sync.discard',
                                                        )}
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </li>
                                    );
                                })}
                            </ul>
                        </ScrollArea>
                    )}
                </PopoverContent>
            </Popover>

            <AlertDialog
                open={confirming !== null}
                onOpenChange={(next) => {
                    if (!next) setConfirming(null);
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('offline_sync.discard_confirm_title')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t('offline_sync.discard_confirm_body')}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>
                            {t('common.cancel')}
                        </AlertDialogCancel>
                        <AlertDialogAction
                            className={cn(
                                'bg-destructive text-white hover:bg-destructive/80',
                            )}
                            onClick={() => {
                                if (confirming) {
                                    void discard(confirming.clientMutationId);
                                }
                                setConfirming(null);
                            }}
                        >
                            {t('offline_sync.discard_confirm_action')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
