'use client';

import { Inbox } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';

import type { RfOutboxEntry, RfOutboxStatus } from './rf-scanner-types';

const STATUS_VARIANT: Record<
    RfOutboxStatus,
    'warning' | 'info' | 'destructive-soft'
> = {
    pending: 'warning',
    syncing: 'info',
    conflict: 'destructive-soft',
    failed: 'destructive-soft',
};

type RfOutboxPanelProps = {
    entries: RfOutboxEntry[];
    syncing: boolean;
    onRemove: (entry: RfOutboxEntry) => void;
    onRetry: (entry: RfOutboxEntry) => void;
    onResolve: (entry: RfOutboxEntry) => void;
};

function entryReference(entry: RfOutboxEntry): string {
    const labels = entry.labels;
    const parts = [
        labels?.warehouse ?? `#${entry.payload.warehouse_id}`,
        labels?.bin ?? `#${entry.payload.warehouse_bin_id}`,
        labels?.product ?? `#${entry.payload.product_id}`,
        labels?.lot ??
            (entry.payload.product_lot_id === null
                ? null
                : `#${entry.payload.product_lot_id}`),
    ].filter(
        (part): part is string =>
            part !== null && part !== undefined && part !== '',
    );

    return parts.join(' · ');
}

export function RfOutboxPanel({
    entries,
    syncing,
    onRemove,
    onRetry,
    onResolve,
}: Readonly<RfOutboxPanelProps>) {
    const { t } = useTranslation();

    return (
        <Card data-testid="rf-outbox">
            <CardHeader>
                <div className="flex items-center justify-between gap-2">
                    <CardTitle className="text-base">
                        {t('page.wms_rf_scanner.outbox_title')}
                    </CardTitle>
                    <Badge variant="secondary" className="tabular-nums">
                        {t('page.wms_rf_scanner.outbox_count', {
                            count: String(entries.length),
                        })}
                    </Badge>
                </div>
                <CardDescription>
                    {t('page.wms_rf_scanner.outbox_description')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                {entries.length === 0 ? (
                    <div
                        className="flex flex-col items-center gap-2 rounded-lg bg-secondary/50 px-4 py-8 text-center"
                        data-testid="rf-outbox-empty"
                    >
                        <Inbox className="size-6 text-muted-foreground" />
                        <p className="text-sm text-muted-foreground">
                            {t('page.wms_rf_scanner.outbox_empty')}
                        </p>
                    </div>
                ) : (
                    <ul className="space-y-3" data-testid="rf-outbox-list">
                        {entries.map((entry) => {
                            const status = entry.status;
                            const removable = status !== 'syncing' && !syncing;

                            return (
                                <li
                                    key={entry.clientOperationId}
                                    className="space-y-3 rounded-lg bg-secondary/50 p-3"
                                    data-testid="rf-outbox-entry"
                                    data-status={status}
                                    data-client-operation-id={
                                        entry.clientOperationId
                                    }
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0 space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="text-sm font-medium">
                                                    {t(
                                                        `page.wms_rf_scanner.operation_${entry.payload.operation_type}`,
                                                    )}
                                                </span>
                                                <Badge
                                                    variant={
                                                        STATUS_VARIANT[status]
                                                    }
                                                >
                                                    {t(
                                                        `page.wms_rf_scanner.outbox_status_${status}`,
                                                    )}
                                                </Badge>
                                            </div>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {entryReference(entry)}
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <div className="text-xs text-muted-foreground">
                                                {t(
                                                    'page.wms_rf_scanner.outbox_quantity',
                                                )}
                                            </div>
                                            <div className="font-semibold tabular-nums">
                                                {entry.payload.quantity}
                                            </div>
                                        </div>
                                    </div>

                                    {entry.payload.scanned_barcode ? (
                                        <p className="truncate text-xs text-muted-foreground">
                                            {t(
                                                'page.wms_rf_scanner.outbox_barcode',
                                            )}
                                            :{' '}
                                            <span className="font-mono text-foreground">
                                                {entry.payload.scanned_barcode}
                                            </span>
                                        </p>
                                    ) : null}

                                    <p className="truncate font-mono text-[11px] text-muted-foreground">
                                        {entry.clientOperationId}
                                    </p>

                                    {entry.lastError ? (
                                        <p className="text-xs text-destructive-foreground">
                                            {entry.lastError}
                                        </p>
                                    ) : null}

                                    <div className="flex flex-wrap items-center gap-2">
                                        {status === 'conflict' ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                onClick={() => onResolve(entry)}
                                                data-testid="rf-outbox-resolve"
                                            >
                                                {t(
                                                    'page.wms_rf_scanner.outbox_resolve',
                                                )}
                                            </Button>
                                        ) : null}
                                        {status === 'failed' ? (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="secondary"
                                                disabled={syncing}
                                                onClick={() => onRetry(entry)}
                                                data-testid="rf-outbox-retry"
                                            >
                                                {t(
                                                    'page.wms_rf_scanner.outbox_retry',
                                                )}
                                            </Button>
                                        ) : null}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="destructive-soft"
                                            disabled={!removable}
                                            onClick={() => onRemove(entry)}
                                            data-testid="rf-outbox-remove"
                                        >
                                            {t(
                                                'page.wms_rf_scanner.outbox_remove',
                                            )}
                                        </Button>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}
