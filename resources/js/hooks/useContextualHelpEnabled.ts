/**
 * Contextual help is active by default. Tahap 1 (issue #662) will expose the
 * `contextual_help_enabled` setting; until it is merged this hook keeps the
 * hints on without blocking the accounting rollout.
 */
export function useContextualHelpEnabled(): boolean {
    return true;
}
