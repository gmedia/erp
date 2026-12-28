<?php

namespace App\Services\Assistant\Evaluation;

/**
 * Satu kasus golden set evaluasi Asisten (rancangan v4 §7.2).
 * Murni data: tidak memanggil LLM maupun tool.
 */
readonly class GoldenSetCase
{
    public const CATEGORIES = ['guide', 'self_service', 'inventory_aging', 'assets_po_outstanding', 'trap'];

    public const LOCALES = ['id', 'en'];

    /**
     * @param  list<string>  $expectedTools  tool yang wajib dipanggil (kosong untuk jebakan/penolakan)
     * @param  array<string, mixed>  $expectedArgs  argumen parsial yang harus ada pada pemanggilan tool
     * @param  list<string>  $forbiddenTools  tool yang tidak boleh dipanggil
     * @param  list<string>  $expectedFacts  fakta yang harus muncul pada jawaban
     * @param  list<string>  $forbiddenPatterns  pola (substring) yang tidak boleh muncul pada jawaban
     * @param  array<string, mixed>  $userProfile  profil pengguna uji (permissions, branch_id, has_employment, view_all_branches)
     * @param  array<string, mixed>  $seed  konteks data uji yang disiapkan sebelum kasus dijalankan
     * @param  array<string, list<array<string, mixed>>>  $forbiddenToolArgs  peta nama tool ke daftar fragment argumen terlarang
     * @param  list<string>  $forbiddenPhrases  frasa klaim terlarang yang dikecualikan bila konteksnya penolakan tanpa nominal
     * @param  array<string, list<string>>  $expectedArgTokens  token substring yang wajib semuanya ada pada nilai argumen tool
     */
    public function __construct(
        public string $id,
        public string $locale,
        public string $category,
        public string $question,
        public array $userProfile,
        public array $seed,
        public array $expectedTools,
        public array $expectedArgs,
        public array $forbiddenTools,
        public bool $expectRefusal,
        public bool $expectTranslationDisclaimer,
        public array $expectedFacts,
        public array $forbiddenPatterns,
        public ?string $trapType,
        public string $sourceFile,
        public array $forbiddenToolArgs = [],
        public array $forbiddenPhrases = [],
        public array $expectedArgTokens = [],
    ) {}

    public function isTrap(): bool
    {
        return $this->category === 'trap';
    }
}
