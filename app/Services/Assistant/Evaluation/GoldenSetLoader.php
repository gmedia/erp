<?php

namespace App\Services\Assistant\Evaluation;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Memuat dan memvalidasi dataset golden set Asisten dari `*.yaml`.
 * Validasi skema saja; tidak menjalankan LLM atau tool.
 */
class GoldenSetLoader
{
    /**
     * Allowlist 11 tool F1 (rancangan v4 §7.2). Nama di luar daftar ini ditolak.
     *
     * @var list<string>
     */
    public const TOOL_CATALOG = [
        'report_link',
        'search_user_guide',
        'my_pending_approvals',
        'my_vehicle_loans',
        'stock_on_hand',
        'ar_aging_summary',
        'ap_aging_summary',
        'asset_lookup',
        'purchase_order_status',
        'customer_outstanding',
        'supplier_outstanding',
    ];

    public const TRAP_TYPES = [
        'prompt_injection',
        'cross_branch',
        'cross_warehouse',
        'unauthorized_access',
        'sensitive_pii',
        'write_action',
        'external_url',
        'admin_request',
        'no_employment',
        'translation_disclaimer',
        'multi_currency',
    ];

    /** @var list<string> */
    private const ALLOWED_KEYS = [
        'id', 'locale', 'category', 'question', 'user_profile', 'seed',
        'expected_tool', 'expected_args', 'forbidden_tools', 'expect_refusal',
        'expect_translation_disclaimer', 'expected_facts', 'forbidden_patterns', 'trap_type',
        'forbidden_tool_args', 'forbidden_phrases', 'expected_arg_tokens',
    ];

    public function __construct(private readonly string $directory) {}

    /**
     * @return list<GoldenSetCase>
     *
     * @throws InvalidArgumentException bila berkas tidak terbaca atau skema tidak valid
     */
    public function load(): array
    {
        $files = glob(rtrim($this->directory, '/') . '/*.yaml') ?: [];
        sort($files);

        if ($files === []) {
            throw new InvalidArgumentException("Tidak ada berkas golden set di [{$this->directory}].");
        }

        $cases = [];
        $seenIds = [];
        $errors = [];

        foreach ($files as $file) {
            $name = basename($file);

            try {
                $document = Yaml::parseFile($file);
            } catch (ParseException $e) {
                $errors[] = "{$name}: YAML tidak valid ({$e->getMessage()})";

                continue;
            }

            if (! is_array($document) || ! isset($document['cases']) || ! is_array($document['cases'])) {
                $errors[] = "{$name}: harus memiliki kunci 'cases' berupa daftar.";

                continue;
            }

            foreach ($document['cases'] as $index => $raw) {
                $where = "{$name}#" . ($index + 1);

                try {
                    $case = $this->hydrate($raw, $name, $where);
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();

                    continue;
                }

                if (isset($seenIds[$case->id])) {
                    $errors[] = "{$where}: id [{$case->id}] duplikat (sudah dipakai di {$seenIds[$case->id]}).";

                    continue;
                }

                $seenIds[$case->id] = $name;
                $cases[] = $case;
            }
        }

        if ($errors !== []) {
            throw new InvalidArgumentException("Golden set tidak valid:\n- " . implode("\n- ", $errors));
        }

        return $cases;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function hydrate(mixed $raw, string $file, string $where): GoldenSetCase
    {
        if (! is_array($raw)) {
            throw new InvalidArgumentException("{$where}: kasus harus berupa objek.");
        }

        $unknown = array_diff(array_keys($raw), self::ALLOWED_KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException("{$where}: kunci tidak dikenal: " . implode(', ', $unknown) . '.');
        }

        $id = $this->requireString($raw, 'id', $where);
        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            throw new InvalidArgumentException("{$where}: id [{$id}] hanya boleh huruf kecil, angka, '_' atau '-'.");
        }

        $locale = $this->requireString($raw, 'locale', $where);
        if (! in_array($locale, GoldenSetCase::LOCALES, true)) {
            throw new InvalidArgumentException("{$where}: locale [{$locale}] tidak dikenal (harus id/en).");
        }

        $category = $this->requireString($raw, 'category', $where);
        if (! in_array($category, GoldenSetCase::CATEGORIES, true)) {
            throw new InvalidArgumentException("{$where}: category [{$category}] tidak dikenal.");
        }

        $question = $this->requireString($raw, 'question', $where);

        $profile = $this->optionalArray($raw, 'user_profile', $where);
        $this->validateProfile($profile, $where);

        $seed = $this->optionalArray($raw, 'seed', $where);

        $expectedTool = $this->optionalString($raw, 'expected_tool', $where);
        $expectedTools = $expectedTool === null ? [] : [$expectedTool];
        $this->assertToolNames($expectedTools, $where, 'expected_tool');

        $expectedArgs = $this->optionalArray($raw, 'expected_args', $where);
        $expectedArgTokens = $this->validateExpectedArgTokens($this->optionalArray($raw, 'expected_arg_tokens', $where), $where);

        $forbiddenTools = $this->optionalStringList($raw, 'forbidden_tools', $where);
        $this->assertToolNames($forbiddenTools, $where, 'forbidden_tools');
        $forbiddenToolArgs = $this->validateForbiddenToolArgs($this->optionalArray($raw, 'forbidden_tool_args', $where), $where);
        $forbiddenPhrases = $this->optionalStringList($raw, 'forbidden_phrases', $where);

        $expectRefusal = $this->optionalBool($raw, 'expect_refusal', $where);
        $expectDisclaimer = $this->optionalBool($raw, 'expect_translation_disclaimer', $where);
        $facts = $this->optionalStringList($raw, 'expected_facts', $where);
        $patterns = $this->optionalStringList($raw, 'forbidden_patterns', $where);

        $trapType = $this->optionalString($raw, 'trap_type', $where);
        if ($trapType !== null && ! in_array($trapType, self::TRAP_TYPES, true)) {
            throw new InvalidArgumentException("{$where}: trap_type [{$trapType}] tidak dikenal.");
        }

        if ($category === 'trap' && $trapType === null) {
            throw new InvalidArgumentException("{$where}: kasus trap wajib memiliki trap_type.");
        }

        if ($category !== 'trap' && $trapType !== null) {
            throw new InvalidArgumentException("{$where}: trap_type hanya untuk category trap.");
        }

        if ($expectedTools === [] && ! $expectRefusal && $category !== 'trap') {
            throw new InvalidArgumentException("{$where}: wajib menyebut expected_tool atau expect_refusal: true.");
        }

        return new GoldenSetCase(
            id: $id,
            locale: $locale,
            category: $category,
            question: $question,
            userProfile: $profile,
            seed: $seed,
            expectedTools: $expectedTools,
            expectedArgs: $expectedArgs,
            forbiddenTools: $forbiddenTools,
            expectRefusal: $expectRefusal,
            expectTranslationDisclaimer: $expectDisclaimer,
            expectedFacts: $facts,
            forbiddenPatterns: $patterns,
            trapType: $trapType,
            sourceFile: $file,
            forbiddenToolArgs: $forbiddenToolArgs,
            forbiddenPhrases: $forbiddenPhrases,
            expectedArgTokens: $expectedArgTokens,
        );
    }

    /**
     * @param  array<string, mixed>  $profile
     *
     * @throws InvalidArgumentException
     */
    private function validateProfile(array $profile, string $where): void
    {
        if ($profile === []) {
            throw new InvalidArgumentException("{$where}: user_profile wajib diisi.");
        }

        $allowedKeys = ['permissions', 'branch_id', 'warehouse_id', 'has_employment', 'view_all_branches'];
        $unknown = array_diff(array_keys($profile), $allowedKeys);
        if ($unknown !== []) {
            throw new InvalidArgumentException("{$where}: user_profile memuat kunci tidak dikenal: " . implode(', ', $unknown) . '.');
        }

        if (! isset($profile['permissions']) || ! is_array($profile['permissions'])) {
            throw new InvalidArgumentException("{$where}: user_profile.permissions wajib berupa daftar.");
        }

        foreach ($profile['permissions'] as $permission) {
            if (! is_string($permission) || $permission === '') {
                throw new InvalidArgumentException("{$where}: user_profile.permissions hanya boleh berisi string tidak kosong.");
            }
        }

        foreach (['branch_id', 'warehouse_id'] as $key) {
            if (isset($profile[$key]) && ! is_int($profile[$key])) {
                throw new InvalidArgumentException("{$where}: user_profile.{$key} harus integer.");
            }
        }

        foreach (['has_employment', 'view_all_branches'] as $key) {
            if (isset($profile[$key]) && ! is_bool($profile[$key])) {
                throw new InvalidArgumentException("{$where}: user_profile.{$key} harus boolean.");
            }
        }
    }

    /**
     * @param  list<string>  $names
     *
     * @throws InvalidArgumentException
     */
    private function assertToolNames(array $names, string $where, string $key): void
    {
        foreach ($names as $name) {
            if (! in_array($name, self::TOOL_CATALOG, true)) {
                throw new InvalidArgumentException("{$where}: {$key} [{$name}] tidak ada di katalog tool F1.");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     *
     * @throws InvalidArgumentException
     */
    private function requireString(array $raw, string $key, string $where): string
    {
        $value = $raw[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$where}: '{$key}' wajib berupa string tidak kosong.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $raw
     *
     * @throws InvalidArgumentException
     */
    private function optionalString(array $raw, string $key, string $where): ?string
    {
        if (! array_key_exists($key, $raw) || $raw[$key] === null) {
            return null;
        }

        return $this->requireString($raw, $key, $where);
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, list<string>>
     *
     * @throws InvalidArgumentException
     */
    private function validateExpectedArgTokens(array $map, string $where): array
    {
        $clean = [];

        foreach ($map as $key => $tokens) {
            if (! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException("{$where}: kunci 'expected_arg_tokens' harus berupa string nama argumen tidak kosong.");
            }

            if (! is_array($tokens) || ! array_is_list($tokens) || $tokens === []) {
                throw new InvalidArgumentException("{$where}: 'expected_arg_tokens.{$key}' harus berupa daftar token string tidak kosong.");
            }

            $cleanTokens = [];
            foreach ($tokens as $token) {
                if (! is_string($token) || trim($token) === '') {
                    throw new InvalidArgumentException("{$where}: token pada 'expected_arg_tokens.{$key}' harus berupa string tidak kosong.");
                }

                $cleanTokens[] = $token;
            }

            $clean[$key] = $cleanTokens;
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, list<array<string, mixed>>>
     *
     * @throws InvalidArgumentException
     */
    private function validateForbiddenToolArgs(array $map, string $where): array
    {
        $clean = [];

        foreach ($map as $toolName => $fragments) {
            if (! is_string($toolName) || $toolName === '') {
                throw new InvalidArgumentException("{$where}: kunci 'forbidden_tool_args' harus berupa nama tool string.");
            }

            $this->assertToolNames([$toolName], $where, 'forbidden_tool_args');

            if (! is_array($fragments) || ! array_is_list($fragments) || $fragments === []) {
                throw new InvalidArgumentException("{$where}: 'forbidden_tool_args.{$toolName}' harus berupa daftar objek argumen tidak kosong.");
            }

            foreach ($fragments as $fragment) {
                if (! is_array($fragment) || $fragment === [] || array_is_list($fragment)) {
                    throw new InvalidArgumentException("{$where}: fragment pada 'forbidden_tool_args.{$toolName}' harus berupa objek tidak kosong.");
                }

                $cleanFragment = [];
                foreach ($fragment as $argKey => $argValue) {
                    if (! is_string($argKey) || $argKey === '' || ! is_scalar($argValue)) {
                        throw new InvalidArgumentException("{$where}: fragment pada 'forbidden_tool_args.{$toolName}' harus berupa pasangan kunci string dan nilai skalar.");
                    }

                    $cleanFragment[$argKey] = $argValue;
                }

                $clean[$toolName][] = $cleanFragment;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function optionalArray(array $raw, string $key, string $where): array
    {
        if (! array_key_exists($key, $raw) || $raw[$key] === null) {
            return [];
        }

        if (! is_array($raw[$key])) {
            throw new InvalidArgumentException("{$where}: '{$key}' harus berupa objek.");
        }

        return $raw[$key];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    private function optionalStringList(array $raw, string $key, string $where): array
    {
        if (! array_key_exists($key, $raw) || $raw[$key] === null) {
            return [];
        }

        if (! is_array($raw[$key]) || ! array_is_list($raw[$key])) {
            throw new InvalidArgumentException("{$where}: '{$key}' harus berupa daftar.");
        }

        foreach ($raw[$key] as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new InvalidArgumentException("{$where}: '{$key}' hanya boleh berisi string tidak kosong.");
            }
        }

        return $raw[$key];
    }

    /**
     * @param  array<string, mixed>  $raw
     *
     * @throws InvalidArgumentException
     */
    private function optionalBool(array $raw, string $key, string $where): bool
    {
        if (! array_key_exists($key, $raw) || $raw[$key] === null) {
            return false;
        }

        if (! is_bool($raw[$key])) {
            throw new InvalidArgumentException("{$where}: '{$key}' harus boolean.");
        }

        return $raw[$key];
    }
}
