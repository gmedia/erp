import axiosInstance from '@/lib/axios';
import axios from 'axios';
import { LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import {
    Navigate,
    useLocation,
    useNavigate,
    useSearchParams,
} from 'react-router-dom';
import { toast } from 'sonner';

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import TwoFactorCodeInput from '@/components/two-factor-code-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import AuthLayout from '@/layouts/auth-layout';
import {
    mustSignInAgain,
    OTP_MAX_LENGTH,
    readTwoFactorChallengeState,
} from '@/lib/two-factor-login';
import { ErrorType, parseApiError } from '@/utils/errorHandling';
import { useToastTranslator } from '@/utils/i18nFallback';

export default function TwoFactorChallenge() {
    const navigate = useNavigate();
    const location = useLocation();
    const { login } = useAuth();
    const { t } = useTranslation();
    const tToast = useToastTranslator('auth_toast');
    const [searchParams] = useSearchParams();
    const socialTicket = searchParams.get('social_ticket') ?? '';
    const challenge = readTwoFactorChallengeState(location.state);
    const [useRecoveryCode, setUseRecoveryCode] = useState(false);
    const [code, setCode] = useState('');
    const [recoveryCode, setRecoveryCode] = useState('');
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState('');

    if (!socialTicket && !challenge) {
        return <Navigate to="/login" replace />;
    }

    const toggleRecoveryMode = () => {
        setUseRecoveryCode(!useRecoveryCode);
        setError('');
        setCode('');
        setRecoveryCode('');
    };

    const showError = (requestError: unknown) => {
        const errorCode = axios.isAxiosError(requestError)
            ? requestError.response?.data?.error_code
            : null;
        const { type, message, details, statusCode } =
            parseApiError(requestError);

        if (mustSignInAgain(errorCode)) {
            toast.error(
                socialTicket ? t('two_factor.social_sign_in_again') : message,
            );
            void navigate('/login', { replace: true });
            return;
        }

        setCode('');
        setRecoveryCode('');

        if (type === ErrorType.VALIDATION || statusCode === 429) {
            setError(
                details?.code?.[0] ?? details?.recovery_code?.[0] ?? message,
            );
        } else {
            toast.error(
                tToast('generic_retry', 'An error occurred. Please try again.'),
            );
        }
    };

    const handleSubmit = async (e: React.SubmitEvent<HTMLFormElement>) => {
        e.preventDefault();
        setProcessing(true);
        setError('');

        const credential = useRecoveryCode
            ? { recovery_code: recoveryCode.trim() }
            : { code };

        try {
            if (socialTicket) {
                const response = await axiosInstance.post(
                    '/api/social/two-factor/verify',
                    { social_ticket: socialTicket, ...credential },
                );
                window.location.assign(
                    `/auth/social/callback#ticket=${encodeURIComponent(
                        response.data.ticket,
                    )}`,
                );
                return;
            }

            const response = await axiosInstance.post(
                '/api/login/two-factor/verify',
                { ticket: challenge?.ticket, ...credential },
            );
            login(response.data.token, response.data);
            void navigate(challenge?.from ?? '/dashboard', { replace: true });
        } catch (requestError: unknown) {
            showError(requestError);
        } finally {
            setProcessing(false);
        }
    };

    const incomplete = useRecoveryCode
        ? recoveryCode.trim() === ''
        : code.length < OTP_MAX_LENGTH;

    return (
        <AuthLayout
            title={
                useRecoveryCode
                    ? t('two_factor.recovery_title')
                    : t('two_factor.challenge_title')
            }
            description={
                useRecoveryCode
                    ? t('two_factor.recovery_description')
                    : t('two_factor.challenge_description')
            }
        >
            <Helmet>
                <title>
                    {`${t('two_factor.title')} - ${import.meta.env.VITE_APP_NAME || 'ERP'}`}
                </title>
            </Helmet>

            <form onSubmit={handleSubmit} className="space-y-6">
                {useRecoveryCode ? (
                    <div className="grid gap-2">
                        <Input
                            name="recovery_code"
                            type="text"
                            aria-label={t('two_factor.recovery_title')}
                            placeholder={t('two_factor.recovery_placeholder')}
                            autoComplete="off"
                            autoCapitalize="none"
                            spellCheck={false}
                            value={recoveryCode}
                            onChange={(e) => setRecoveryCode(e.target.value)}
                            aria-invalid={error !== ''}
                            disabled={processing}
                            autoFocus
                            required
                        />
                        <InputError message={error} />
                    </div>
                ) : (
                    <div className="flex flex-col items-center gap-3 text-center">
                        <TwoFactorCodeInput
                            value={code}
                            onChange={setCode}
                            disabled={processing}
                        />
                        <InputError message={error} />
                    </div>
                )}

                <Button
                    type="submit"
                    className="w-full"
                    disabled={processing || incomplete}
                    data-test="two-factor-submit"
                >
                    {processing && <LoaderCircle className="animate-spin" />}
                    {t('auth.login')}
                </Button>

                <div className="flex flex-col items-center gap-2 text-sm">
                    <Button
                        type="button"
                        variant="link"
                        onClick={toggleRecoveryMode}
                        disabled={processing}
                        data-test="two-factor-toggle-recovery"
                    >
                        {useRecoveryCode
                            ? t('two_factor.use_code')
                            : t('two_factor.use_recovery_code')}
                    </Button>
                    <TextLink to="/login">
                        {t('two_factor.back_to_login')}
                    </TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
