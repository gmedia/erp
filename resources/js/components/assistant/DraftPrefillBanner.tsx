import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { Sparkles } from 'lucide-react';

/** Banner di atas formulir yang diisi dari draf Asisten AI. */
export function DraftPrefillBanner() {
    const { t } = useTranslation();

    return (
        <Alert
            className="border-warning bg-warning-soft text-foreground"
            data-testid="assistant-draft-prefill-banner"
            role="status"
        >
            <Sparkles className="size-4 text-warning" />
            <AlertTitle>{t('assistant.draft.prefill_banner.title')}</AlertTitle>
            <AlertDescription>
                {t('assistant.draft.prefill_banner.description')}
            </AlertDescription>
        </Alert>
    );
}
