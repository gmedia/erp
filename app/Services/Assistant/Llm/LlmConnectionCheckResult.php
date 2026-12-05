<?php

namespace App\Services\Assistant\Llm;

readonly class LlmConnectionCheckResult
{
    public function __construct(
        public bool $ok,
        public bool $supportsTools,
        public ?string $errorCode,
        public int $latencyMs,
        public ?string $model = null,
    ) {}
}
