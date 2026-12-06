<?php

namespace App\Services\Assistant\Knowledge;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Pencarian panduan lokal tanpa stemmer: token overlap + sinonim ERP + boost heading.
 *
 * Indeks (chunk + posting token) disimpan di cache runtime dengan key
 * `assistant:knowledge:{hash}`. Hash korpus berubah = key berubah = indeks dibangun ulang.
 */
final class KnowledgeSearch
{
    public const CACHE_PREFIX = 'assistant:knowledge:';

    public const HEADING_WEIGHT = 3.0;

    public const CONTENT_WEIGHT = 1.0;

    /**
     * Token 2 huruf yang tetap dipertahankan (singkatan modul ERP).
     */
    private const SHORT_TOKENS = ['po', 'pr', 'ar', 'ap', 'gr', 'gl', 'so', 'id', 'hr'];

    private const STOPWORDS = [
        'yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'dengan', 'atau', 'pada', 'ini', 'itu', 'ada',
        'bagaimana', 'cara', 'apa', 'the', 'and', 'for', 'how', 'what', 'to', 'of', 'in', 'on', 'a', 'an',
        'is', 'are', 'with', 'saya', 'anda', 'bisa', 'mau', 'ingin',
    ];

    private const INDEX_TTL_SECONDS = 86400;

    public function __construct(
        private readonly GuideParser $parser,
    ) {}

    /**
     * Bangun ulang indeks dari korpus dan simpan ke cache runtime.
     *
     * @return array{hash: string, chunk_count: int, file_count: int}
     */
    public function rebuildIndex(?string $docsDir = null): array
    {
        $hash = $this->parser->corpusHash($docsDir);
        $index = $this->buildIndex($hash, $docsDir);

        Cache::put(self::CACHE_PREFIX . $hash, $index, self::INDEX_TTL_SECONDS);

        return [
            'hash' => $hash,
            'chunk_count' => count($index['chunks']),
            'file_count' => $index['file_count'],
        ];
    }

    /**
     * @return list<KnowledgeHit>
     */
    public function search(string $query, int $limit = 5, ?string $docsDir = null): array
    {
        $tokens = $this->tokenize($query);

        if ($tokens === [] || $limit < 1) {
            return [];
        }

        $index = $this->loadIndex($docsDir);
        $scores = $this->scoreChunks($tokens, $index);

        if ($scores === []) {
            return [];
        }

        arsort($scores, SORT_NUMERIC);

        $hits = [];
        $seen = [];

        foreach (array_keys($scores) as $chunkId) {
            if (count($hits) >= $limit) {
                break;
            }

            /** @var GuideChunk $chunk */
            $chunk = $index['chunks'][$chunkId];

            // Satu sub-bagian panduan (source + heading) hanya tampil sekali, dengan skor tertinggi.
            $dedupKey = $chunk->source . "\0" . $chunk->heading;

            if (isset($seen[$dedupKey])) {
                continue;
            }

            $seen[$dedupKey] = true;

            $hits[] = new KnowledgeHit(
                slug: $chunk->slug,
                anchor: $chunk->anchor,
                heading: $chunk->heading,
                snippet: $this->snippet($chunk->content),
                url: $this->buildUrl($chunk->slug, $chunk->anchor),
                score: round($scores[$chunkId], 4),
            );
        }

        return $hits;
    }

    /**
     * Normalisasi kueri: lowercase, tanda baca -> spasi, buang stopword,
     * pertahankan token >=3 huruf atau singkatan ERP dua huruf, lalu tambahkan sinonim.
     *
     * @return list<string>
     */
    public function tokenize(string $text): array
    {
        $normalized = Str::lower($text);
        $normalized = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized);
        $normalized = trim($normalized);

        if ($normalized === '') {
            return [];
        }

        $tokens = [];

        foreach (array_values(array_filter(explode(' ', $normalized), fn (string $t): bool => $t !== '')) as $word) {
            if (in_array($word, self::STOPWORDS, true)) {
                continue;
            }

            if (strlen($word) >= 3 || in_array($word, self::SHORT_TOKENS, true)) {
                $tokens[] = $word;
            }
        }

        return array_values(array_unique([...$tokens, ...$this->expandSynonyms($normalized, $tokens)]));
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function expandSynonyms(string $normalized, array $tokens): array
    {
        $expansions = KnowledgeSynonyms::expansions();
        $expanded = [];

        // Frasa multi-kata lebih dulu (mis. "pinjam mobil").
        foreach ($expansions as $term => $others) {
            $matched = str_contains($term, ' ')
                ? str_contains(' ' . $normalized . ' ', ' ' . $term . ' ')
                : in_array($term, $tokens, true);

            if (! $matched) {
                continue;
            }

            foreach ([$term, ...$others] as $phrase) {
                foreach (explode(' ', $phrase) as $piece) {
                    if (strlen($piece) >= 2 && ! in_array($piece, self::STOPWORDS, true)) {
                        $expanded[] = $piece;
                    }
                }
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * @param  list<string>  $queryTokens
     * @param  array{chunks: list<GuideChunk>, postings: array<string, array<int, float>>}  $index
     * @return array<int, float>
     */
    private function scoreChunks(array $queryTokens, array $index): array
    {
        $scores = [];

        foreach ($queryTokens as $token) {
            foreach ($index['postings'][$token] ?? [] as $chunkId => $weight) {
                $scores[$chunkId] = ($scores[$chunkId] ?? 0.0) + $weight;
            }
        }

        return $scores;
    }

    /**
     * @return array{chunks: list<GuideChunk>, postings: array<string, array<int, float>>, file_count: int}
     */
    private function loadIndex(?string $docsDir): array
    {
        $hash = $this->parser->corpusHash($docsDir);
        $store = Cache::store();
        $key = self::CACHE_PREFIX . $hash;

        /** @var array{chunks: list<GuideChunk>, postings: array<string, array<int, float>>, file_count: int}|null $cached */
        $cached = $store->get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $index = $this->buildIndex($hash, $docsDir);
        $store->put($key, $index, self::INDEX_TTL_SECONDS);

        return $index;
    }

    /**
     * @return array{chunks: list<GuideChunk>, postings: array<string, array<int, float>>, file_count: int}
     */
    private function buildIndex(string $hash, ?string $docsDir): array
    {
        $chunks = $this->parser->parseCorpus($docsDir);
        $postings = [];

        foreach ($chunks as $chunkId => $chunk) {
            $headingTokens = $this->indexTokens($chunk->heading);
            $contentTokens = $this->indexTokens($chunk->content);

            // Bobot per kehadiran (bukan frekuensi) agar pengulangan kata di isi tidak mengalahkan heading.
            $weights = [];

            foreach ($contentTokens as $token) {
                $weights[$token] = self::CONTENT_WEIGHT;
            }

            foreach ($headingTokens as $token) {
                $weights[$token] = self::HEADING_WEIGHT + self::CONTENT_WEIGHT;
            }

            foreach ($weights as $token => $weight) {
                $postings[$token][$chunkId] = $weight;
            }
        }

        return [
            'chunks' => $chunks,
            'postings' => $postings,
            'file_count' => count($this->parser->guideFiles($docsDir)),
        ];
    }

    /**
     * @return list<string>
     */
    private function indexTokens(string $text): array
    {
        $normalized = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Str::lower($text));
        $words = array_filter(explode(' ', trim($normalized)), fn (string $w): bool => $w !== '');

        return array_values(array_filter(
            $words,
            fn (string $w): bool => ! in_array($w, self::STOPWORDS, true)
                && (strlen($w) >= 3 || in_array($w, self::SHORT_TOKENS, true)),
        ));
    }

    private function snippet(string $content): string
    {
        // `-` hanya dianggap markup bila berdiri sendiri: bullet di awal baris (`- item`)
        // atau garis pemisah/separator tabel (`---`). Tanda hubung di tengah kata, path
        // URL (`/vehicle-loans/request`), dan kode (`VL-2026-0001`) dipertahankan.
        $withoutBullets = (string) preg_replace('/^[ \t]*[-*+][ \t]+/m', ' ', $content);
        $withoutRules = (string) preg_replace('/(?:^|(?<=\s))-{2,}(?=\s|$)/m', ' ', $withoutBullets);
        $plain = (string) preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace('/[#*_`>|]+/', ' ', $withoutRules)));
        $plain = trim($plain);

        if (mb_strlen($plain) <= KnowledgeHit::SNIPPET_MAX_LENGTH) {
            return $plain;
        }

        // Sisakan ruang untuk elipsis agar total tidak melebihi batas.
        return rtrim(mb_substr($plain, 0, KnowledgeHit::SNIPPET_MAX_LENGTH - 1)) . '…';
    }

    private function buildUrl(string $slug, ?string $anchor): string
    {
        $url = '/user-guide?slug=' . rawurlencode($slug);

        if ($anchor !== null && $anchor !== '') {
            $url .= '#' . $anchor;
        }

        return $url;
    }
}
