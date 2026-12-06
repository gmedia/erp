import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import { Sparkles } from 'lucide-react';

interface DraftPrefillBannerProps {
    warnings?: readonly string[];
}

/** Banner di atas formulir yang diisi dari draf Asisten AI. */
export function DraftPrefillBanner({ warnings = [] }: DraftPrefillBannerProps) {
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
                {warnings.length > 0 && (
                    <div
                        className="mt-2 block"
                        data-testid="assistant-draft-prefill-warnings"
                    >
                        <span className="font-medium">
                            {t('assistant.draft.warnings_title')}
                        </span>
                        <ul className="list-disc pl-5">
                            {warnings.map((warning, index) => (
                                <li key={`warning-${index}`}>{warning}</li>
                            ))}
                        </ul>
                    </div>
                )}
            </AlertDescription>
        </Alert>
    );
}
