import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { toast } from 'sonner';

/**
 * Tampilkan galat validasi server di field yang tepat, sedangkan galat lain
 * (atau galat validasi untuk field yang tidak ada di formulir) menjadi toast.
 */
export function applyFormApiError(
    error: unknown,
    fallbackMessage: string,
    knownFields: readonly string[],
    setFieldErrors: (errors: Record<string, string>) => void,
): void {
    const parsed = parseApiError(error);
    const allErrors = mapFirstValidationErrors(error);
    const known = new Set(knownFields);
    const fieldErrors: Record<string, string> = {};
    const unknownMessages: string[] = [];

    for (const [field, message] of Object.entries(allErrors)) {
        if (known.has(field)) {
            fieldErrors[field] = message;
        } else if (message !== '') {
            unknownMessages.push(message);
        }
    }

    if (Object.keys(fieldErrors).length > 0) {
        setFieldErrors(fieldErrors);
    }

    if (unknownMessages.length > 0) {
        toast.error(unknownMessages[0]);
        return;
    }

    if (Object.keys(fieldErrors).length > 0) {
        return;
    }

    toast.error(parsed.message || fallbackMessage);
}

export function toastApiError(error: unknown, fallbackMessage: string): void {
    const parsed = parseApiError(error);

    toast.error(parsed.message || fallbackMessage);
}
