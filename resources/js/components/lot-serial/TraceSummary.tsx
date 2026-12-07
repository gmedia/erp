'use client';

import { LotSerialStatusBadge } from './LotSerialStatusBadge';

interface TraceSummaryProps {
    kind: 'lot' | 'serial';
    productName: string | null | undefined;
    status: string;
}

export function TraceSummary({
    kind,
    productName,
    status,
}: Readonly<TraceSummaryProps>) {
    return (
        <div className="flex flex-wrap items-center gap-2 text-sm">
            <span className="font-medium text-foreground">
                {productName ?? '-'}
            </span>
            <LotSerialStatusBadge kind={kind} status={status} />
        </div>
    );
}
