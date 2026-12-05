<?php

namespace App\Services\Assistant\Llm;

use RuntimeException;
use Throwable;

/**
 * Message TIDAK boleh memuat api_key, header Authorization, atau body mentah
 * dari penyedia. Hanya errorCode dan status HTTP yang boleh dipakai.
 */
class LlmClientException extends RuntimeException
{
    public const CLOUD_DISABLED = 'assistant.cloud_disabled';

    public const INVALID_URL = 'assistant.invalid_url';

    public const HTTP_ERROR = 'assistant.http_error';

    public const CONNECTION_ERROR = 'assistant.connection_error';

    public const INVALID_RESPONSE = 'assistant.invalid_response';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
