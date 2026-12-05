<?php

namespace App\Services\Assistant\Knowledge;

/**
 * Potongan panduan pengguna hasil parsing satu heading markdown.
 */
final readonly class GuideChunk
{
    public function __construct(
        public string $slug,
        public string $source,
        public ?string $anchor,
        public string $heading,
        public string $content,
        public string $locale,
        public string $hash,
    ) {}
}
