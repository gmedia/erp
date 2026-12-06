'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import api from '@/lib/axios';
import { formatDateTime, formatNumber } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import type { ReactNode } from 'react';

export interface TraceMovement {
    id: number;
    stock_movement_id: number;
    quantity: string;
    moved_at: string;
    movement: {
        movement_type: string;
        reference_number: string | null;
        warehouse: { id: number; code: string; name: string };
    };
}

export interface TraceResponse<T> {
    data: { lot?: T; serial?: T; timeline: TraceMovement[] };
}

interface TraceabilityTimelineDialogProps {
    open: boolean;
    onClose: () => void;
    title: ReactNode;
    endpoint: string | null;
    queryKey: readonly unknown[];
    renderSummary: (entity: unknown) => ReactNode;
}

export function TraceabilityTimelineDialog({
    open,
    onClose,
    title,
    endpoint,
    queryKey,
    renderSummary,
}: Readonly<TraceabilityTimelineDialogProps>) {
    const query = useQuery({
        queryKey,
        enabled: open && endpoint !== null,
        queryFn: async () => {
            const response = await api.get<TraceResponse<unknown>>(
                endpoint as string,
            );
            return response.data;
        },
    });

    const payload = query.data?.data;
    const entity = payload?.lot ?? payload?.serial;

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={title}
            description={
                <LabelText
                    label={{
                        key: 'page.lot_serial.trace_description',
                        fallback:
                            'Stock movements recorded for this item, newest first.',
                    }}
                />
            }
            contentClassName="sm:max-w-2xl"
        >
            {query.isLoading && (
                <div className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Loader2 className="size-4 animate-spin" aria-hidden />
                    <LabelText
                        label={{
                            key: 'common.loading',
                            fallback: 'Loading...',
                        }}
                    />
                </div>
            )}
            {entity !== undefined && renderSummary(entity)}
            {payload && payload.timeline.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    <LabelText
                        label={{
                            key: 'page.lot_serial.trace_empty',
                            fallback: 'No stock movements recorded yet.',
                        }}
                    />
                </p>
            )}
            {payload && payload.timeline.length > 0 && (
                <ol className="flex flex-col gap-2">
                    {[...payload.timeline].reverse().map((row) => (
                        <li
                            key={row.id}
                            className="flex flex-col gap-1 rounded-md border border-border p-3"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Badge variant="outline">
                                    {row.movement.movement_type.replace(
                                        /_/g,
                                        ' ',
                                    )}
                                </Badge>
                                <span className="text-xs text-muted-foreground">
                                    {formatDateTime(row.moved_at)}
                                </span>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span className="text-foreground">
                                    {row.movement.warehouse.name}
                                    {row.movement.reference_number
                                        ? ` · ${row.movement.reference_number}`
                                        : ''}
                                </span>
                                <span className="font-medium tabular-nums">
                                    {formatNumber(row.quantity, {
                                        maximumFractionDigits: 4,
                                    })}
                                </span>
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </ViewModalShell>
    );
}
