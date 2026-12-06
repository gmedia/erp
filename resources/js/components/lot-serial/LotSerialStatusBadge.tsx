'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    LOT_STATUS_VARIANT,
    SERIAL_STATUS_VARIANT,
    statusLabelKey,
} from './lot-serial-helpers';

interface LotSerialStatusBadgeProps {
    kind: 'lot' | 'serial';
    status: string;
}

export function LotSerialStatusBadge({
    kind,
    status,
}: Readonly<LotSerialStatusBadgeProps>) {
    const variants =
        kind === 'lot' ? LOT_STATUS_VARIANT : SERIAL_STATUS_VARIANT;
    return (
        <Badge variant={variants[status] ?? 'outline'}>
            <LabelText label={statusLabelKey(kind, status)} />
        </Badge>
    );
}
