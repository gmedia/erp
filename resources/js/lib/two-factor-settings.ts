import axios from '@/lib/axios';

export interface TwoFactorSetupData {
    qr_code_svg: string;
    secret_key: string;
}

interface RecoveryCodesResponse {
    recovery_codes: string[];
}

const BASE_URL = '/api/two-factor';

export async function startTwoFactorSetup(
    currentPassword: string,
): Promise<TwoFactorSetupData> {
    const { data } = await axios.post<TwoFactorSetupData>(BASE_URL, {
        current_password: currentPassword,
    });

    return data;
}

/** Turns 2FA on and returns the recovery codes. */
export async function confirmTwoFactorSetup(code: string): Promise<string[]> {
    const { data } = await axios.post<RecoveryCodesResponse>(
        `${BASE_URL}/confirm`,
        { code },
    );

    return data.recovery_codes;
}

export async function disableTwoFactor(currentPassword: string): Promise<void> {
    await axios.delete(BASE_URL, {
        data: { current_password: currentPassword },
    });
}

export async function fetchRecoveryCodes(
    currentPassword: string,
): Promise<string[]> {
    const { data } = await axios.post<RecoveryCodesResponse>(
        `${BASE_URL}/recovery-codes`,
        { current_password: currentPassword },
    );

    return data.recovery_codes;
}

export async function regenerateRecoveryCodes(
    currentPassword: string,
): Promise<string[]> {
    const { data } = await axios.put<RecoveryCodesResponse>(
        `${BASE_URL}/recovery-codes`,
        { current_password: currentPassword },
    );

    return data.recovery_codes;
}

/** For administrators: turns 2FA off for another user, confirmed with the administrator's own password. */
export async function resetUserTwoFactor(
    userUlid: string,
    currentPassword: string,
): Promise<void> {
    await axios.post(`/api/users/${userUlid}/two-factor/reset`, {
        current_password: currentPassword,
    });
}
