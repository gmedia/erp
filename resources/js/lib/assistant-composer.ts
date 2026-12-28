export const COMPOSER_MAX_MESSAGE_LENGTH = 4000;
export const COMPOSER_CHAR_COUNTER_THRESHOLD = 3200;

export function shouldSubmitComposerOnEnter(
    key: string,
    shiftKey: boolean,
    isComposing: boolean,
    isMobile: boolean,
): boolean {
    if (key !== 'Enter' || shiftKey || isComposing || isMobile) {
        return false;
    }

    return true;
}

export function shouldShowComposerCharCounter(draftLength: number): boolean {
    return draftLength >= COMPOSER_CHAR_COUNTER_THRESHOLD;
}
