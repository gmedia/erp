import InputError from '@/components/input-error';
import TwoFactorCodeInput from '@/components/two-factor-code-input';
import TwoFactorRecoveryCodeList from '@/components/two-factor-recovery-code-list';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import { OTP_MAX_LENGTH } from '@/lib/two-factor-login';
import {
    confirmTwoFactorSetup,
    type TwoFactorSetupData,
} from '@/lib/two-factor-settings';
import { parseApiError } from '@/utils/errorHandling';
import { Check, Copy, Loader2 } from 'lucide-react';
import { useState } from 'react';

function ScanStep({
    setupData,
    onNext,
}: Readonly<{ setupData: TwoFactorSetupData; onNext: () => void }>) {
    const { t } = useTranslation();
    const [copiedText, copy] = useClipboard();
    const copied = copiedText === setupData.secret_key;

    return (
        <div className="space-y-5">
            {/* White on purpose, also in dark mode: scanners need the contrast. */}
            <div
                className="mx-auto w-fit rounded-lg bg-white p-4"
                role="img"
                aria-label={t('two_factor.qr_label')}
                // The SVG is drawn by the backend from a generated secret, not from user markup.
                dangerouslySetInnerHTML={{ __html: setupData.qr_code_svg }}
            />

            <div className="space-y-2">
                <p className="text-sm text-muted-foreground">
                    {t('two_factor.setup_manual')}
                </p>
                <div className="flex items-center gap-2">
                    <Input
                        readOnly
                        value={setupData.secret_key}
                        aria-label={t('two_factor.secret_key')}
                        className="font-mono"
                        data-test="two-factor-secret-key"
                    />
                    <Button
                        type="button"
                        variant="secondary"
                        size="icon"
                        aria-label={
                            copied
                                ? t('two_factor.copied')
                                : t('two_factor.secret_key_copy')
                        }
                        onClick={() => void copy(setupData.secret_key)}
                    >
                        {copied ? <Check /> : <Copy />}
                    </Button>
                </div>
            </div>

            <Button type="button" className="w-full" onClick={onNext}>
                {t('two_factor.continue')}
            </Button>
        </div>
    );
}

function VerifyStep({
    onBack,
    onConfirmed,
}: Readonly<{
    onBack: () => void;
    onConfirmed: (recoveryCodes: string[]) => void;
}>) {
    const { t } = useTranslation();
    const [code, setCode] = useState('');
    const [error, setError] = useState('');
    const [processing, setProcessing] = useState(false);

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setError('');

        try {
            onConfirmed(await confirmTwoFactorSetup(code));
        } catch (requestError: unknown) {
            const { message, details } = parseApiError(requestError);
            setError(details?.code?.[0] ?? message);
            setCode('');
            setProcessing(false);
        }
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-5">
            <div className="flex flex-col items-center gap-3">
                <TwoFactorCodeInput
                    value={code}
                    onChange={setCode}
                    disabled={processing}
                />
                <InputError message={error} className="text-center" />
            </div>
            <div className="flex gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    className="flex-1"
                    onClick={onBack}
                    disabled={processing}
                >
                    {t('common.back')}
                </Button>
                <Button
                    type="submit"
                    className="flex-1"
                    disabled={processing || code.length < OTP_MAX_LENGTH}
                    data-test="two-factor-confirm"
                >
                    {processing && <Loader2 className="animate-spin" />}
                    {t('common.confirm')}
                </Button>
            </div>
        </form>
    );
}

interface TwoFactorSetupModalProps {
    setupData: TwoFactorSetupData;
    /** Called once 2FA is on; the modal stays open to show the recovery codes. */
    onEnabled: () => void;
    onClose: () => void;
}

export default function TwoFactorSetupModal({
    setupData,
    onEnabled,
    onClose,
}: Readonly<TwoFactorSetupModalProps>) {
    const { t } = useTranslation();
    const [step, setStep] = useState<'setup' | 'verify' | 'codes'>('setup');
    const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);

    const handleConfirmed = (codes: string[]) => {
        setRecoveryCodes(codes);
        setStep('codes');
        onEnabled();
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                className="sm:max-w-md"
                // A stray click outside must not throw away the key or the recovery codes.
                onInteractOutside={(event) => event.preventDefault()}
            >
                <DialogHeader>
                    <DialogTitle>{t(`two_factor.${step}_title`)}</DialogTitle>
                    <DialogDescription>
                        {t(`two_factor.${step}_description`)}
                    </DialogDescription>
                </DialogHeader>

                {step === 'setup' && (
                    <ScanStep
                        setupData={setupData}
                        onNext={() => setStep('verify')}
                    />
                )}
                {step === 'verify' && (
                    <VerifyStep
                        onBack={() => setStep('setup')}
                        onConfirmed={handleConfirmed}
                    />
                )}
                {step === 'codes' && (
                    <div className="space-y-5">
                        <TwoFactorRecoveryCodeList codes={recoveryCodes} />
                        <Button
                            type="button"
                            className="w-full"
                            onClick={onClose}
                        >
                            {t('two_factor.codes_saved')}
                        </Button>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
