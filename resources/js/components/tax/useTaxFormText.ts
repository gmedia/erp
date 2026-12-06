'use client';

import { type TranslatableLabel } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';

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
