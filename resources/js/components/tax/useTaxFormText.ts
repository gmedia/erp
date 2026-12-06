'use client';

import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';
import { useState } from 'react';

export function useTaxFormText(prefix: string) {
    const { t } = useTranslation();

    const ft = (key: string, fallback: string): TranslatableLabel => ({
        key: `${prefix}.${key}`,
        fallback,
    });

    const tf = (key: string, fallback: string): string => {
        const fullKey = `${prefix}.${key}`;
        const translated = t(fullKey);

        return translated === fullKey ? fallback : translated;
    };

    return { ft, tf };
}

export function useFormOpenCycleKey(open: boolean, entityKey: string): string {
    const [cycle, setCycle] = useState(0);
    const [wasOpen, setWasOpen] = useState(open);

    if (open !== wasOpen) {
        setWasOpen(open);
        if (open) {
            setCycle((current) => current + 1);
        }
    }

    return `${entityKey}-${cycle}`;
}
