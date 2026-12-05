<?php

namespace App\Services\Assistant\Evaluation;

/**
 * Hasil aktual satu kasus golden set: tool call yang terjadi, isi jawaban akhir,
 * dan apakah asisten menolak permintaan.
 */
readonly class GoldenSetOutcome
{
    /**
     * @param  list<array{name: string, arguments: array<string, mixed>}>  $toolCalls
     */
    public function __construct(
        public array $toolCalls,
        public string $answer,
        public bool $refused,
    ) {}
}
