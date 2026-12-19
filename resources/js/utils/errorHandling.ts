import { toast } from 'sonner';

type ErrorTranslator = (key: string, params?: Record<string, string>) => string;

let translateKey: ErrorTranslator | null = null;

export function registerErrorTranslator(translator: ErrorTranslator | null) {
    translateKey = translator;
}

function localizedError(key: string, fallback: string): string {
    return translateRegistered(`api_error.${key}`, fallback);
}

export function translateRegistered(
    key: string,
    fallback: string,
    params?: Record<string, string>,
): string {
    const translated = translateKey?.(key, params);

    return translated && translated !== key ? translated : fallback;
}

// Error types for better error handling
export enum ErrorType {
    NETWORK = 'network',
    VALIDATION = 'validation',
    UNAUTHORIZED = 'unauthorized',
    FORBIDDEN = 'forbidden',
    NOT_FOUND = 'not_found',
    SERVER = 'server',
    UNKNOWN = 'unknown',
}

export interface ApiError {
    type: ErrorType;
    message: string;
    details?: Record<string, string[]>;
    statusCode?: number;
}

// Parse axios error into structured error
export function parseApiError(error: unknown): ApiError {
    const axiosError = error as {
        response?: {
            status: number;
            data?: { message?: string; errors?: Record<string, string[]> };
        };
    };

    if (!axiosError?.response) {
        // Network error
        return {
            type: ErrorType.NETWORK,
            message: localizedError(
                'network',
                'Network connection failed. Please check your internet connection.',
            ),
        };
    }

    const { status, data } = axiosError.response;

    switch (status) {
        case 400:
            return {
                type: ErrorType.VALIDATION,
                message:
                    data?.message ||
                    localizedError('invalid_request', 'Invalid request data.'),
                details: data?.errors,
                statusCode: status,
            };

        case 401:
            return {
                type: ErrorType.UNAUTHORIZED,
                message: localizedError(
                    'unauthorized',
                    'Authentication required. Please log in again.',
                ),
                statusCode: status,
            };

        case 403:
            return {
                type: ErrorType.FORBIDDEN,
                message: localizedError(
                    'forbidden',
                    'You do not have permission to perform this action.',
                ),
                statusCode: status,
            };

        case 404:
            return {
                type: ErrorType.NOT_FOUND,
                message:
                    data?.message ||
                    localizedError(
                        'not_found',
                        'The requested resource was not found.',
                    ),
                statusCode: status,
            };

        case 422:
            return {
                type: ErrorType.VALIDATION,
                message:
                    data?.message ||
                    localizedError('validation_failed', 'Validation failed.'),
                details: data?.errors,
                statusCode: status,
            };

        case 500:
        case 502:
        case 503:
        case 504:
            return {
                type: ErrorType.SERVER,
                message: localizedError(
                    'server',
                    'Server error. Please try again later.',
                ),
                statusCode: status,
            };

        default:
            return {
                type: ErrorType.UNKNOWN,
                message:
                    data?.message ||
                    localizedError(
                        'unexpected',
                        'An unexpected error occurred.',
                    ),
                statusCode: status,
            };
    }
}

// Handle and display error to user
export function handleApiError(
    error: unknown,
    fallbackMessage: string,
): ApiError {
    const parsedError = parseApiError(error);

    // Show appropriate toast based on error type
    switch (parsedError.type) {
        case ErrorType.VALIDATION:
            toast.error(parsedError.message);
            break;

        case ErrorType.UNAUTHORIZED:
        case ErrorType.FORBIDDEN:
            toast.error(parsedError.message);
            // Could trigger logout or redirect here
            break;

        case ErrorType.NETWORK:
        case ErrorType.SERVER:
            toast.error(parsedError.message);
            break;

        case ErrorType.NOT_FOUND:
            toast.error(parsedError.message);
            break;

        default:
            toast.error(fallbackMessage);
    }

    return parsedError;
}

export function mapFirstValidationErrors(
    error: unknown,
): Record<string, string> {
    const parsedError = parseApiError(error);

    if (parsedError.type !== ErrorType.VALIDATION || !parsedError.details) {
        return {};
    }

    const formattedErrors: Record<string, string> = {};

    Object.keys(parsedError.details).forEach((key) => {
        formattedErrors[key] = parsedError.details?.[key]?.[0] ?? '';
    });

    return formattedErrors;
}

// Create user-friendly error message for specific operations
export function createOperationErrorMessage(
    operation: string,
    entityName: string,
    error: ApiError,
): string {
    switch (error.type) {
        case ErrorType.VALIDATION:
            return `Please check your input and try again.`;

        case ErrorType.NETWORK:
            return `Failed to ${operation} ${entityName}. Please check your connection.`;

        case ErrorType.UNAUTHORIZED:
            return `You need to be logged in to ${operation} ${entityName}.`;

        case ErrorType.FORBIDDEN:
            return `You don't have permission to ${operation} ${entityName}.`;

        case ErrorType.NOT_FOUND:
            return `${entityName} not found or may have been deleted.`;

        case ErrorType.SERVER:
            return `Server error while trying to ${operation} ${entityName}. Please try again later.`;

        default:
            return `Failed to ${operation} ${entityName}. Please try again.`;
    }
}
