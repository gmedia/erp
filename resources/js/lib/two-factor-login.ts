/**
 * Second login step: `POST /api/login` answers with a ticket instead of a token
 * when the account has two-factor authentication on.
 */

export const OTP_MAX_LENGTH = 6;

/** Router state handed from the login page to `/two-factor-challenge`. */
export interface TwoFactorChallengeState {
    ticket: string;
    from: string;
}

function asRecord(value: unknown): Record<string, unknown> {
    return typeof value === 'object' && value !== null
        ? (value as Record<string, unknown>)
        : {};
}

/** The ticket from a login response, or null when it already carries a token. */
export function twoFactorTicketFrom(payload: unknown): string | null {
    const { requires_two_factor: required, two_factor_ticket: ticket } =
        asRecord(payload);

    return required === true && typeof ticket === 'string' && ticket !== ''
        ? ticket
        : null;
}

export function readTwoFactorChallengeState(
    state: unknown,
): TwoFactorChallengeState | null {
    const { ticket, from } = asRecord(state);

    if (typeof ticket !== 'string' || ticket === '') {
        return null;
    }

    return {
        ticket,
        from: typeof from === 'string' && from !== '' ? from : '/dashboard',
    };
}

const DEAD_TICKET_CODES = new Set([
    'two_factor.ticket_invalid',
    'two_factor.attempts_exceeded',
    // Social login: a ticket allows a single attempt.
    'ticket_invalid',
    'invalid_two_factor_code',
]);

/** True when another code can't help and the user has to sign in again. */
export function mustSignInAgain(errorCode: unknown): boolean {
    return typeof errorCode === 'string' && DEAD_TICKET_CODES.has(errorCode);
}
