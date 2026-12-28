export function assistantErrorMessageKey(
    code: string | null | undefined,
    httpStatus?: number | null,
): string {
    switch (code) {
        case 'assistant.quota_exceeded':
            return 'assistant.errors.quota_exceeded';
        case 'assistant.turn_in_progress':
            return 'assistant.errors.turn_in_progress';
        case 'assistant.installation_busy':
            return 'assistant.errors.installation_busy';
        case 'assistant.llm_unavailable':
            return 'assistant.errors.llm_unavailable';
        case 'assistant.timeout':
        case 'job_failed':
            return 'assistant.errors.timeout';
        case 'assistant.provider_failed':
            return 'assistant.errors.provider_failed';
        default:
            return httpStatus === 429
                ? 'assistant.errors.rate_limited'
                : 'assistant.errors.generic';
    }
}
