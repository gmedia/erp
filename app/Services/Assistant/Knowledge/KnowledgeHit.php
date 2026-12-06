<?php

namespace App\Services\Assistant\Knowledge;

/**
 * Hasil pencarian panduan: tautan relatif aman ke halaman Panduan Pengguna.
 */
final readonly class KnowledgeHit
{
    public const SNIPPET_MAX_LENGTH = 140;

    public function __construct(
        public string $slug,
        public ?string $anchor,
        public string $heading,
        public string $snippet,
        public string $url,
        public float $score,
    ) {}
}
