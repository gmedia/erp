import TwoFactorPasswordDialog from '@/components/two-factor-password-dialog';
import TwoFactorRecoveryCodeList from '@/components/two-factor-recovery-code-list';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import {
    fetchRecoveryCodes,
    regenerateRecoveryCodes,
} from '@/lib/two-factor-settings';
import { useToastTranslator } from '@/utils/i18nFallback';
import { Eye, EyeOff, LockKeyhole, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

export default function TwoFactorRecoveryCodes() {
    const { t } = useTranslation();
    const tToast = useToastTranslator('page_toast');
    const [codes, setCodes] = useState<string[] | null>(null);
    const [pendingAction, setPendingAction] = useState<
        'view' | 'regenerate' | null
    >(null);

    const viewCodes = async (password: string) => {
        setCodes(await fetchRecoveryCodes(password));
        setPendingAction(null);
    };

    const regenerateCodes = async (password: string) => {
        setCodes(await regenerateRecoveryCodes(password));
        setPendingAction(null);
        toast.success(
            tToast(
                'recovery_codes_regenerated',
                'Recovery codes regenerated successfully.',
            ),
        );
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-3">
                    <LockKeyhole className="size-4" aria-hidden="true" />
                    {t('two_factor.codes_title')}
                </CardTitle>
                <CardDescription>
                    {t('two_factor.codes_description')}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                <div className="flex flex-wrap gap-3">
                    <Button
                        type="button"
                        variant="secondary"
                        aria-expanded={codes !== null}
                        onClick={() =>
                            codes === null
                                ? setPendingAction('view')
                                : setCodes(null)
                        }
                    >
                        {codes === null ? <Eye /> : <EyeOff />}
                        {codes === null
                            ? t('two_factor.codes_view')
                            : t('two_factor.codes_hide')}
                    </Button>
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => setPendingAction('regenerate')}
                    >
                        <RefreshCw />
                        {t('two_factor.codes_regenerate')}
                    </Button>
                </div>

                {codes !== null && <TwoFactorRecoveryCodeList codes={codes} />}
            </CardContent>

            {pendingAction === 'view' && (
                <TwoFactorPasswordDialog
                    title={t('two_factor.codes_view')}
                    description={t('two_factor.password_prompt')}
                    confirmLabel={t('two_factor.continue')}
                    onConfirm={viewCodes}
                    onFailure={() =>
                        toast.error(t('two_factor.codes_load_failed'))
                    }
                    onClose={() => setPendingAction(null)}
                />
            )}
            {pendingAction === 'regenerate' && (
                <TwoFactorPasswordDialog
                    title={t('two_factor.codes_regenerate')}
                    description={t('two_factor.codes_regenerate_warning')}
                    confirmLabel={t('two_factor.codes_regenerate')}
                    onConfirm={regenerateCodes}
                    onFailure={() =>
                        toast.error(
                            tToast(
                                'recovery_codes_regenerate_failed',
                                'Failed to regenerate recovery codes.',
                            ),
                        )
                    }
                    onClose={() => setPendingAction(null)}
                />
            )}
        </Card>
    );
}
