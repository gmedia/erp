<?php

namespace App\Services\Assistant\Llm;

interface LlmClient
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>  $options  Mis. `has_executed_tools` (bool) untuk melarang retry.
     *
     * @throws LlmClientException
     */
    public function chat(array $messages, array $tools = [], array $options = []): LlmResult;

    /**
     * Cek kemampuan tool-calling dengan 1 prompt singkat + tool dummy `ping`.
     * Tidak pernah melempar; kegagalan dikembalikan sebagai errorCode.
     *
     * @param  array<string, mixed>  $options
     */
    public function testToolCall(array $options = []): LlmConnectionCheckResult;
}
