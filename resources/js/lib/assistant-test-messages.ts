const ERROR_MESSAGE_KEYS: Record<string, string> = {
    'assistant.cloud_disabled': 'admin.assistant.test_error_cloud_disabled',
    'assistant.invalid_url': 'admin.assistant.test_error_invalid_url',
    'assistant.http_error': 'admin.assistant.test_error_http',
    'assistant.connection_error': 'admin.assistant.test_error_connection',
    'assistant.invalid_response': 'admin.assistant.test_error_invalid_response',
};

const UNKNOWN_ERROR_KEY = 'admin.assistant.test_error_unknown';

export function assistantErrorMessageKey(
    errorCode: string | null | undefined,
): string {
    const key = errorCode ? ERROR_MESSAGE_KEYS[errorCode] : undefined;

    return key !== undefined &&
        Object.hasOwn(ERROR_MESSAGE_KEYS, errorCode ?? '')
        ? key
        : UNKNOWN_ERROR_KEY;
}
