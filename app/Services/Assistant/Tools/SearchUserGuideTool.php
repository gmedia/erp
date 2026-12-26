<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Services\Assistant\Knowledge\GuideParser;
use App\Services\Assistant\Knowledge\KnowledgeHit;
use App\Services\Assistant\Knowledge\KnowledgeSearch;
use Illuminate\Validation\ValidationException;

/**
 * Mencari Panduan Pengguna lokal. Hanya membaca korpus panduan; tidak menyentuh
 * data bisnis dan tidak memakai identitas user, sehingga cukup login saja.
 */
final class SearchUserGuideTool extends AbstractAssistantTool
{
    public const MAX_QUERY_LENGTH = 255;

    public const DEFAULT_LIMIT = 3;

    public const MIN_LIMIT = 1;

    public const MAX_LIMIT = 5;

    /** Pola URL internal aman: path relatif, bukan protocol-relative. */
    private const SAFE_URL_PATTERN = '/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/';

    public function __construct(private readonly KnowledgeSearch $search) {}

    public function name(): string
    {
        return 'search_user_guide';
    }

    public function description(): string
    {
        return 'Search the built-in user guide (Panduan Pengguna) of the ERP and return matching sections '
            . 'with an in-app link. Use this to answer how-to questions about features and procedures.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['query'],
            'properties' => [
                'query' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => self::MAX_QUERY_LENGTH,
                    'description' => 'Search keywords or the question to look up in the user guide.',
                ],
                'locale' => [
                    'type' => 'string',
                    'enum' => ['id', 'en'],
                    'description' => 'Guide language. Bundled guides are in Indonesian; en falls back to Indonesian guide sections.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => self::MIN_LIMIT,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'Maximum number of sections to return.',
                ],
            ],
        ];
    }

    public function requiresAuthOnly(): bool
    {
        return true;
    }

    public function permissionsAny(): array
    {
        return [];
    }

    public function scopeMode(): string
    {
        return 'none';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $query = $this->normalizeQuery($args['query'] ?? null);
        $limit = $this->resolveSearchLimit($args['limit'] ?? null);
        $locale = $args['locale'] ?? null;
        $this->assertValidLocale($locale);

        // Korpus hanya tersedia dalam Bahasa Indonesia: locale 'en' memakai fallback korpus ini.
        $results = $this->projectHits($this->search->search($query, $limit));

        return new ToolInvocationResult(
            data: ['results' => $results],
            rowCount: count($results),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Validasi query: wajib non-kosong setelah trim dan maksimal 255 karakter.
     *
     * @throws ValidationException 422
     */
    private function normalizeQuery(mixed $value): string
    {
        $query = is_string($value) ? trim($value) : '';

        if ($query === '') {
            throw ValidationException::withMessages([
                'query' => ['Argumen query wajib diisi dan tidak boleh kosong.'],
            ]);
        }

        if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
            throw ValidationException::withMessages([
                'query' => ['Argumen query maksimal ' . self::MAX_QUERY_LENGTH . ' karakter.'],
            ]);
        }

        return $query;
    }

    /**
     * Batasi limit ke rentang 1..5. Nilai kosong memakai default 3.
     */
    private function resolveSearchLimit(mixed $value): int
    {
        if (! is_int($value)) {
            return self::DEFAULT_LIMIT;
        }

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, $value));
    }

    /**
     * Locale non-null harus salah satu nilai enum schema ('id' atau 'en').
     *
     * @throws ValidationException
     */
    private function assertValidLocale(mixed $locale): void
    {
        if ($locale === null || $locale === GuideParser::LOCALE || $locale === 'en') {
            return;
        }

        throw ValidationException::withMessages([
            'locale' => ['Argumen locale harus id atau en.'],
        ]);
    }

    /**
     * Proyeksi allowlist: judul, bagian, cuplikan terpotong, dan URL internal aman.
     *
     * @param  list<KnowledgeHit>  $hits
     * @return list<array{title: string, section: string, snippet: string, url: string}>
     */
    private function projectHits(array $hits): array
    {
        $rows = [];

        foreach ($hits as $hit) {
            if (preg_match(self::SAFE_URL_PATTERN, $hit->url) !== 1) {
                continue;
            }

            $rows[] = [
                'title' => ToolInvocationResult::truncateUntrustedText($hit->heading),
                'section' => $hit->slug,
                'snippet' => ToolInvocationResult::truncateUntrustedText($hit->snippet, KnowledgeHit::SNIPPET_MAX_LENGTH),
                'url' => $hit->url,
            ];
        }

        return $rows;
    }
}
