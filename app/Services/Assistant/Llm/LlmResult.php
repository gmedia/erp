<?php

namespace App\Services\Assistant\Llm;

readonly class LlmResult
{
    /**
     * @param  list<LlmToolCall>  $toolCalls
     */
    public function __construct(
        public ?string $content,
        public array $toolCalls,
        public string $finishReason,
        public LlmUsage $usage,
        public string $model,
        public int $latencyMs,
    ) {}
}
