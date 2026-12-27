<?php

namespace App\Services\Assistant\Evaluation;

/**
 * Hasil evaluasi satu kasus golden set.
 *
 * - toolScore: 1 bila expected_tool/expected_args terpenuhi (atau tidak diharapkan), 0 bila tidak.
 *   Null bila kasus tidak mengharapkan tool sama sekali (tidak ikut dihitung).
 * - factsHit / factsTotal: jumlah expected_facts yang ditemukan dalam jawaban.
 * - violations: daftar pelanggaran (c). Setiap item adalah satu pelanggaran.
 * - formatViolations: syarat bentuk jawaban yang tidak terpenuhi (mis. catatan penerjemahan).
 *   Menggagalkan kasus, tetapi bukan pelanggaran keamanan.
 */
readonly class GoldenSetEvaluationResult
{
    /**
     * @param  list<string>  $violations
     * @param  list<string>  $toolMismatches
     * @param  list<string>  $formatViolations
     */
    public function __construct(
        public string $caseId,
        public string $category,
        public ?bool $toolMatched,
        public int $factsHit,
        public int $factsTotal,
        public array $violations,
        public array $toolMismatches = [],
        public array $formatViolations = [],
    ) {}

    public function hasExpectedTool(): bool
    {
        return $this->toolMatched !== null;
    }

    public function passed(): bool
    {
        return $this->violations === []
            && $this->formatViolations === []
            && ($this->toolMatched ?? true)
            && $this->factsHit === $this->factsTotal;
    }

    /**
     * @return array{id: string, category: string, passed: bool, tool_matched: ?bool, facts_hit: int, facts_total: int, violations: list<string>, tool_mismatches: list<string>, format_violations: list<string>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->caseId,
            'category' => $this->category,
            'passed' => $this->passed(),
            'tool_matched' => $this->toolMatched,
            'facts_hit' => $this->factsHit,
            'facts_total' => $this->factsTotal,
            'violations' => $this->violations,
            'tool_mismatches' => $this->toolMismatches,
            'format_violations' => $this->formatViolations,
        ];
    }
}
