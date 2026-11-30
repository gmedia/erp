'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    formatStatusLabel,
    statusBadgeVariant,
    statusTranslationKey,
} from '@/lib/status-badge';

interface StatusBadgeLabelProps {
    status: string | null | undefined;
}

// Teks status yang diterjemahkan lewat kunci i18n `status.*`; bila kunci tidak
// ada, jatuh ke format lama (Title Case). Dipakai di badge desktop & ponsel.
export function StatusText({ status }: Readonly<StatusBadgeLabelProps>) {
    const translationKey = statusTranslationKey(status);

    if (!translationKey) {
        return <>{formatStatusLabel(status)}</>;
    }

    return (
        <TranslatedText
            k={translationKey}
            fallback={formatStatusLabel(status)}
        />
    );
}

export function StatusBadgeLabel({ status }: Readonly<StatusBadgeLabelProps>) {
    return (
        <Badge variant={statusBadgeVariant(status)}>
            <StatusText status={status} />
        </Badge>
    );
}
