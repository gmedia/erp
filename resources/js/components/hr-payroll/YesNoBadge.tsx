'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';

/** Lencana Ya/Tidak untuk atribut boolean non-status (mis. kena pajak). */
export function YesNoBadge({ value }: Readonly<{ value: boolean }>) {
    return (
        <Badge variant={value ? 'success' : 'neutral'}>
            {value ? (
                <TranslatedText k="hr_payroll.yes" fallback="Yes" />
            ) : (
                <TranslatedText k="hr_payroll.no" fallback="No" />
            )}
        </Badge>
    );
}
