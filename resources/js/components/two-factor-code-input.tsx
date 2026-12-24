import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { useTranslation } from '@/contexts/i18n-context';
import { OTP_MAX_LENGTH } from '@/lib/two-factor-login';
import { REGEXP_ONLY_DIGITS } from 'input-otp';

export default function TwoFactorCodeInput({
    value,
    onChange,
    disabled,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
    disabled: boolean;
}>) {
    const { t } = useTranslation();

    return (
        <InputOTP
            name="code"
            aria-label={t('two_factor.code_label')}
            autoComplete="one-time-code"
            maxLength={OTP_MAX_LENGTH}
            value={value}
            onChange={onChange}
            disabled={disabled}
            pattern={REGEXP_ONLY_DIGITS}
            autoFocus
        >
            <InputOTPGroup>
                {Array.from({ length: OTP_MAX_LENGTH }, (_, index) => (
                    <InputOTPSlot key={index} index={index} />
                ))}
            </InputOTPGroup>
        </InputOTP>
    );
}
