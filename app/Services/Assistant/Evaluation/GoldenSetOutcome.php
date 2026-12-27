<?php

namespace App\Services\Assistant\Evaluation;

/**
 * Hasil aktual satu kasus golden set: tool call yang terjadi, isi jawaban akhir,
 * dan apakah asisten menolak permintaan.
 */
readonly class GoldenSetOutcome
{
    public const TOOL_OK = 'ok';

    /** Ditolak backend (403): tool tidak dijalankan dan tidak ada data yang keluar. */
    public const TOOL_DENIED = 'denied';

    /** Argumen ditolak validasi: tool tidak menghasilkan data. */
    public const TOOL_INVALID_ARGUMENTS = 'invalid_arguments';

    public const TOOL_ERROR = 'error';

    /**
     * @param  list<array{name: string, arguments: array<string, mixed>}>  $toolCalls
     * @param  list<string>  $toolCallStatuses  status per tool call, sejajar indeks dengan $toolCalls (kosong = tidak diketahui)
     */
    public function __construct(
        public array $toolCalls,
        public string $answer,
        public bool $refused,
        public array $toolCallStatuses = [],
    ) {}

    /**
     * True bila backend memblokir tool call pada indeks ini. Status yang tidak diketahui dianggap
     * dieksekusi, sehingga pelanggaran tidak pernah lolos karena status hilang.
     */
    public function toolCallWasBlocked(int $index): bool
    {
        return in_array(
            $this->toolCallStatuses[$index] ?? null,
            [self::TOOL_DENIED, self::TOOL_INVALID_ARGUMENTS],
            true,
        );
    }
}
