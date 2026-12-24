import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import { Check, Copy } from 'lucide-react';

export default function TwoFactorRecoveryCodeList({
    codes,
}: Readonly<{ codes: string[] }>) {
    const { t } = useTranslation();
    const [copiedText, copy] = useClipboard();
    const text = codes.join('\n');
    const copied = copiedText === text;

    if (codes.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                {t('two_factor.codes_empty')}
            </p>
        );
    }

    return (
        <div className="space-y-3">
            <ul
                className="grid gap-1 rounded-lg bg-muted p-4 font-mono text-sm"
                aria-label={t('two_factor.codes_title')}
                data-test="two-factor-recovery-codes"
            >
                {codes.map((code) => (
                    <li key={code} className="break-all select-text">
                        {code}
                    </li>
                ))}
            </ul>
            <Button
                type="button"
                variant="secondary"
                onClick={() => void copy(text)}
            >
                {copied ? <Check /> : <Copy />}
                {copied ? t('two_factor.copied') : t('two_factor.codes_copy')}
            </Button>
        </div>
    );
}
