<?php

namespace App\Services\Assistant\Knowledge;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Memecah berkas `docs/user-guide-*.md` menjadi potongan per heading.
 *
 * Slug dan anchor sengaja identik dengan UserGuideController agar tautan hasil
 * pencarian (`/user-guide?slug=...#anchor`) mengarah ke bagian yang sama di halaman Panduan.
 */
final class GuideParser
{
    public const LOCALE = 'id';

    private const GLOB_PATTERN = 'user-guide-*.md';

    /**
     * Daftar berkas panduan terurut nama, agar hash dan urutan indeks deterministik.
     *
     * @return list<string>
     */
    public function guideFiles(?string $docsDir = null): array
    {
        $files = File::glob($this->resolveDocsDir($docsDir) . DIRECTORY_SEPARATOR . self::GLOB_PATTERN);
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Hash SHA-256 deterministik seluruh korpus: nama berkas + isi, berurutan.
     */
    public function corpusHash(?string $docsDir = null): string
    {
        $context = hash_init('sha256');

        foreach ($this->guideFiles($docsDir) as $path) {
            hash_update($context, basename($path) . "\0" . File::get($path) . "\0");
        }

        return hash_final($context);
    }

    /**
     * @return list<GuideChunk>
     */
    public function parseCorpus(?string $docsDir = null): array
    {
        $chunks = [];

        foreach ($this->guideFiles($docsDir) as $path) {
            array_push($chunks, ...$this->parseFile($path));
        }

        return $chunks;
    }

    /**
     * @return list<GuideChunk>
     */
    public function parseFile(string $path): array
    {
        $filename = basename($path, '.md');
        $slug = Str::after($filename, 'user-guide-');
        $source = basename($path);

        $chunks = [];
        $heading = null;
        $anchor = null;
        $buffer = [];
        $inFence = false;

        $flush = function (?string $heading, ?string $anchor) use (&$chunks, &$buffer, $slug, $source): void {
            $content = trim(implode("\n", $buffer));

            if ($heading !== null && $content !== '') {
                $chunks[] = $this->makeChunk($slug, $source, $anchor, $heading, $content);
            }

            $buffer = [];
        };

        foreach (preg_split('/\R/', File::get($path)) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $inFence = ! $inFence;
            }

            if (! $inFence && preg_match('/^(#{1,3})\s+(.+?)\s*$/', $line, $matches) === 1) {
                $flush($heading, $anchor);

                $heading = trim($matches[2]);
                $anchor = strlen($matches[1]) === 1 ? null : $this->headingSlug($heading);

                continue;
            }

            $buffer[] = $line;
        }

        $flush($heading, $anchor);

        return $chunks;
    }

    /**
     * Sama dengan UserGuideController::headingSlug(): "1. Laporan Neraca" -> "laporan-neraca".
     */
    public function headingSlug(string $heading): ?string
    {
        $text = (string) preg_replace('/^\d+[.)]\s*/', '', trim($heading));
        $text = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));

        return preg_match('/^[a-z0-9\-]+$/', $text) === 1 ? $text : null;
    }

    private function makeChunk(string $slug, string $source, ?string $anchor, string $heading, string $content): GuideChunk
    {
        return new GuideChunk(
            slug: $slug,
            source: $source,
            anchor: $anchor,
            heading: $heading,
            content: $content,
            locale: self::LOCALE,
            hash: hash('sha256', implode("\0", [$slug, (string) $anchor, $heading, $content])),
        );
    }

    private function resolveDocsDir(?string $docsDir): string
    {
        return rtrim($docsDir ?? base_path('docs'), DIRECTORY_SEPARATOR);
    }
}
