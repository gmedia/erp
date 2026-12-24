import { ShieldBan, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { toast } from 'sonner';

import { SettingsSection } from '@/components/common/settings';
import TwoFactorPasswordDialog from '@/components/two-factor-password-dialog';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import {
    disableTwoFactor,
    startTwoFactorSetup,
    type TwoFactorSetupData,
} from '@/lib/two-factor-settings';
import { useToastTranslator } from '@/utils/i18nFallback';

export default function TwoFactor() {
    const { t } = useTranslation();
    const tToast = useToastTranslator('settings_toast');
    const { user, refreshAuth } = useAuth();
    const [pendingAction, setPendingAction] = useState<
        'enable' | 'disable' | null
    >(null);
    const [setupData, setSetupData] = useState<TwoFactorSetupData | null>(null);
    const enabled = user?.two_factor_enabled === true;

    const handleEnable = async (password: string) => {
        setSetupData(await startTwoFactorSetup(password));
        setPendingAction(null);
    };

    const handleDisable = async (password: string) => {
        await disableTwoFactor(password);
        setPendingAction(null);
        toast.success(t('two_factor.disabled'));
        await refreshAuth();
    };

    return (
        <AppLayout
            breadcrumbs={[
                {
                    title: t('two_factor.title'),
                    href: '/settings/two-factor',
                },
            ]}
        >
            <Helmet>
                <title>
                    {`${t('two_factor.title')} - ${import.meta.env.VITE_APP_NAME || 'ERP'}`}
                </title>
            </Helmet>

            <SettingsLayout>
                <SettingsSection
                    title={t('two_factor.title')}
                    description={
                        enabled
                            ? t('two_factor.enabled_description')
                            : t('two_factor.disabled_description')
                    }
                    actions={
                        enabled ? (
                            <Button
                                type="button"
                                variant="destructive-soft"
                                onClick={() => setPendingAction('disable')}
                                data-test="two-factor-disable"
                            >
                                <ShieldBan />
                                {t('two_factor.disable')}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                onClick={() => setPendingAction('enable')}
                                data-test="two-factor-enable"
                            >
                                <ShieldCheck />
                                {t('two_factor.enable')}
                            </Button>
                        )
                    }
                >
                    <div className="space-y-6 pt-2">
                        <Badge
                            variant={enabled ? 'success' : 'neutral'}
                            data-test="two-factor-status"
                        >
                            {enabled
                                ? t('two_factor.status_enabled')
                                : t('two_factor.status_disabled')}
                        </Badge>

                        {enabled && <TwoFactorRecoveryCodes />}
                    </div>
                </SettingsSection>

                {pendingAction === 'enable' && (
                    <TwoFactorPasswordDialog
                        title={t('two_factor.enable')}
                        description={t('two_factor.password_prompt')}
                        confirmLabel={t('two_factor.continue')}
                        onConfirm={handleEnable}
                        onFailure={() =>
                            toast.error(
                                tToast(
                                    'two_factor_enable_failed',
                                    'Failed to enable two-factor authentication.',
                                ),
                            )
                        }
                        onClose={() => setPendingAction(null)}
                    />
                )}
                {pendingAction === 'disable' && (
                    <TwoFactorPasswordDialog
                        title={t('two_factor.disable')}
                        description={t('two_factor.disable_warning')}
                        confirmLabel={t('two_factor.disable')}
                        destructive
                        onConfirm={handleDisable}
                        onFailure={() =>
                            toast.error(
                                tToast(
                                    'two_factor_disable_failed',
                                    'Failed to disable two-factor authentication.',
                                ),
                            )
                        }
                        onClose={() => setPendingAction(null)}
                    />
                )}
                {setupData !== null && (
                    <TwoFactorSetupModal
                        setupData={setupData}
                        onEnabled={() => void refreshAuth()}
                        onClose={() => setSetupData(null)}
                    />
                )}
            </SettingsLayout>
        </AppLayout>
    );
}
