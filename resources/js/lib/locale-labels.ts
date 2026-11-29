export const localeLabels: Record<string, { label: string }> = {
    en: { label: 'English' },
    id: { label: 'Indonesia' },
};

export function getLocaleLabel(locale: string): string {
    return localeLabels[locale]?.label ?? locale;
}
