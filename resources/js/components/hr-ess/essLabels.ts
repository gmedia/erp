import { type TranslatableLabel } from '@/components/common/TranslatedText';

/** Label halaman ESS: kunci `page.hr_ess.*` dengan fallback English. */
export const essLabel = (key: string, fallback: string): TranslatableLabel => ({
    key: `page.hr_ess.${key}`,
    fallback,
});

/** Label field form ESS: kunci `form_fields.hr_ess.*` dengan fallback English. */
export const essFormLabel = (
    key: string,
    fallback: string,
): TranslatableLabel => ({
    key: `form_fields.hr_ess.${key}`,
    fallback,
});
