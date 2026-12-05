<?php

namespace App\Services\Assistant\Llm;

readonly class LlmUsage
{
    public function __construct(
        public int $tokensIn,
        public int $tokensOut,
        public bool $estimated = false,
    ) {}
}
