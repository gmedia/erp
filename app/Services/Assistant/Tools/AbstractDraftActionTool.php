<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Product;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Basis tool draft Asisten F2 (T2D-PR4, #1010).
 *
 * Tool draft TIDAK PERNAH menulis, mengubah, atau menghapus baris bisnis. Mereka hanya
 * membaca data master (dibatasi cabang yang diizinkan) untuk menyusun payload prefill
 * formulir SPA. Pengguna wajib meninjau dan mengirim formulir sendiri.
 *
 * Tidak ada properti mutable per-request: aman untuk Octane (stateless).
 */
abstract class AbstractDraftActionTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public const MAX_ITEMS = 20;

    public const DRAFT_NOTE = 'Draft pratinjau saja; belum disimpan ke database. Pengguna wajib meninjau dan mengirim formulir.';

    /** Batas karakter catatan teks bebas yang masuk prefill. */
    protected const NOTES_MAX = 1000;

    private const MATCH_LIMIT = 2;

    /** Maksimum kandidat yang disebutkan pada peringatan kandidat parsial/ambigu. */
    private const CANDIDATE_LIMIT = 3;

    public function scopeMode(): string
    {
        return 'branch';
    }

    /** Tipe draft yang dikenali frontend: vehicle_loan | purchase_request | sales_quotation | sales_order. */
    abstract protected function draftType(): string;

    /** Rute SPA formulir tujuan prefill. */
    abstract protected function targetRoute(): string;

    /** Judul ringkas kartu pratinjau. */
    abstract protected function draftTitle(): string;

    /**
     * Cabang efektif: null = semua cabang (view_all_branches); int = cabang user yang diizinkan.
     *
     * @throws ApiErrorException 403 bila user tidak punya penempatan aktif
     */
    protected function effectiveBranch(User $user): ?int
    {
        return $this->resolveStrictBranch($user, null);
    }

    /**
     * Hasil kanonik tool draft. `persisted` selalu false.
     *
     * @param  array<string, mixed>  $prefill
     * @param  list<string>  $summaryLines
     * @param  list<string>  $warnings
     * @param  array<string, mixed>  $args
     */
    protected function draftResult(array $prefill, array $summaryLines, array $warnings, array $args): ToolInvocationResult
    {
        return new ToolInvocationResult(
            data: [
                'draft_action' => [
                    'type' => $this->draftType(),
                    'title' => $this->draftTitle(),
                    'target_route' => $this->targetRoute(),
                    'prefill' => $prefill,
                    'summary_lines' => $summaryLines,
                    'warnings' => $warnings,
                ],
                'persisted' => false,
                'note' => self::DRAFT_NOTE,
            ],
            rowCount: 1,
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Pelanggan dalam cabang efektif saja. Hanya id dan nama (tanpa PII).
     * Kecocokan persis lebih dulu; LIKE hanya bila persis tidak ditemukan.
     *
     * @return array{status: 'found'|'missing'|'ambiguous'|'partial', item: array{id: int, name: string}|null, candidates: list<array<string, mixed>>}
     */
    protected function matchCustomer(?string $query, ?int $branchId, ?User $user = null): array
    {
        $term = $this->cleanQuery($query);

        if ($term === null) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
        }

        $base = Customer::query()
            ->select(['id', 'name'])
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId));

        // Batas perusahaan (#1178): pelanggan perusahaan lain tidak boleh cocok walau branch_id null.
        if ($user !== null) {
            $this->scopeToUserCompany($base, $user, 'customers.company_id');
        }

        ['rows' => $matches, 'exact' => $isExact] = $this->matchRows($base, 'name', $term);

        return $this->singleMatch($matches, $isExact, fn (Model $c): array => ['id' => (int) $c->getKey(), 'name' => (string) $c->getAttribute('name')]);
    }

    /**
     * Produk aktif dalam cabang efektif (produk global branch_id NULL ikut).
     * Hanya kecocokan persis code/name yang `found`; kandidat LIKE tunggal berstatus `partial`
     * dan TIDAK mengisi item prefill.
     *
     * @return array{status: 'found'|'missing'|'ambiguous'|'partial', item: array<string, mixed>|null, candidates: list<array<string, mixed>>}
     */
    protected function matchProduct(string $query, ?int $branchId, ?User $user = null): array
    {
        $term = $this->cleanQuery($query);

        if ($term === null) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
        }

        $base = Product::query()
            ->active()
            ->select(['id', 'code', 'name', 'unit_id', 'cost', 'selling_price'])
            ->when($branchId !== null, fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
                ->whereNull('branch_id')
                ->orWhere('branch_id', $branchId)));

        // Produk global (branch_id NULL) tetap wajib milik perusahaan user (#1178).
        if ($user !== null) {
            $this->scopeToUserCompany($base, $user, 'products.company_id');
        }

        ['rows' => $matches, 'exact' => $isExact] = $this->matchRows($base, ['code', 'name'], $term);

        return $this->singleMatch($matches, $isExact, fn (Model $p): array => [
            'id' => (int) $p->getKey(),
            'code' => (string) $p->getAttribute('code'),
            'name' => (string) $p->getAttribute('name'),
            'unit_id' => $p->getAttribute('unit_id') === null ? null : (int) $p->getAttribute('unit_id'),
            'cost' => $p->getAttribute('cost') === null ? null : (string) $p->getAttribute('cost'),
            'selling_price' => $p->getAttribute('selling_price') === null ? null : (string) $p->getAttribute('selling_price'),
        ]);
    }

    /**
     * Departemen (nama saja; tanpa cabang). Kecocokan persis lalu LIKE aman.
     *
     * @return array{status: 'found'|'missing'|'ambiguous'|'partial', item: array{id: int, name: string}|null, candidates: list<array<string, mixed>>}
     */
    protected function matchDepartment(?string $query): array
    {
        $term = $this->cleanQuery($query);

        if ($term === null) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
        }

        ['rows' => $matches, 'exact' => $isExact] = $this->matchRows(Department::query()->select(['id', 'name']), 'name', $term);

        return $this->singleMatch($matches, $isExact, fn (Model $d): array => ['id' => (int) $d->getKey(), 'name' => (string) $d->getAttribute('name')]);
    }

    /**
     * Tanggal `Y-m-d` yang valid, atau null bila format/tanggal tidak sah.
     */
    protected function sanitizeDate(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }

        // DateTimeImmutable::createFromFormat tidak melempar exception (Carbon 3 melempar pada input tidak valid).
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof DateTimeImmutable && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * Kuantitas positif dalam desimal polos (maks 6 desimal). Null bila tidak valid.
     */
    protected function normalizeQuantity(mixed $value): ?string
    {
        $plain = $this->plainDecimal($value, 6);

        return $plain !== null && (float) $plain > 0 ? $plain : null;
    }

    /**
     * Harga satuan non-negatif dalam desimal polos (maks 2 desimal). Null bila tidak valid.
     */
    protected function normalizeUnitPrice(mixed $value): ?string
    {
        $plain = $this->plainDecimal($value, 2);

        return $plain !== null && (float) $plain >= 0 ? $plain : null;
    }

    /**
     * Daftar item dibatasi MAX_ITEMS. Entri bukan objek diabaikan.
     *
     * @param  array<string, mixed>  $args
     * @return list<array<string, mixed>>
     */
    protected function itemsFrom(array $args): array
    {
        $items = $args['items'] ?? [];

        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter(
            array_slice($items, 0, self::MAX_ITEMS),
            static fn (mixed $item): bool => is_array($item),
        ));
    }

    /**
     * Rapikan kueri bebas: spasi dinormalisasi, dipotong 100 karakter. Kosong = null.
     */
    protected function cleanQuery(?string $query): ?string
    {
        if ($query === null) {
            return null;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', $query));

        return $clean === '' ? null : mb_substr($clean, 0, 100);
    }

    /**
     * Item baris produk untuk formulir pembelian/penjualan. Baris tanpa produk sah dilewati
     * dengan peringatan, sehingga satu baris buruk tidak menggagalkan draft. Kandidat parsial
     * tidak dipilihkan: item tidak dimasukkan ke prefill dan jumlah diminta tetap disebut.
     *
     * @param  array<string, mixed>  $args
     * @param  list<string>  $warnings
     * @param  bool  $withUnitPrice  true = penawaran/pesanan (harga jual), false = permintaan pembelian (estimasi biaya)
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    protected function resolveProductItems(array $args, ?int $branchId, array &$warnings, bool $withUnitPrice, ?User $user = null): array
    {
        $items = [];
        $summary = [];

        foreach ($this->itemsFrom($args) as $index => $raw) {
            $query = $this->cleanQuery(is_string($raw['product_query'] ?? null) ? $raw['product_query'] : null);
            $quantity = $this->normalizeQuantity($raw['quantity'] ?? null);
            $line = $index + 1;

            if ($query === null) {
                $warnings[] = "Item {$line}: nama atau kode produk kosong. Lengkapi di formulir.";

                continue;
            }

            if ($quantity === null) {
                $warnings[] = "Item {$line}: jumlah tidak valid. Isi jumlah positif di formulir.";

                continue;
            }

            $product = $this->matchProduct($query, $branchId, $user);

            if ($product['status'] === 'partial') {
                $candidatesText = $this->formatCandidateNames($product['candidates']);
                $warnings[] = "Item {$line}: produk \"{$query}\" tidak cocok persis; kandidat terdekat {$candidatesText}. Pilih produk di formulir. Jumlah diminta: {$quantity}.";
                $summary[] = "Item {$line}: produk \"{$query}\" belum dipilih (jumlah diminta: {$quantity})";

                continue;
            }

            if ($product['status'] !== 'found') {
                $warnings[] = $product['status'] === 'ambiguous'
                    ? "Item {$line}: produk \"{$query}\" ditemukan lebih dari satu. Pilih produk di formulir."
                    : "Item {$line}: produk \"{$query}\" tidak ditemukan di cabang Anda.";

                continue;
            }

            $price = $withUnitPrice
                ? ($this->normalizeUnitPrice($raw['unit_price'] ?? null) ?? $product['item']['selling_price'])
                : $product['item']['cost'];

            $row = [
                'product_id' => $product['item']['id'],
                'unit_id' => $product['item']['unit_id'],
                'quantity' => $quantity,
            ];

            if ($withUnitPrice) {
                $row['unit_price'] = $price;
            } else {
                $row['estimated_unit_price'] = $price;
                $rawNotes = is_string($raw['notes'] ?? null) ? $raw['notes'] : null;
                $row['notes'] = ToolInvocationResult::truncateUntrustedText($rawNotes, self::NOTES_MAX) ?: null;
            }

            $items[] = $row;
            $summary[] = "Produk: {$product['item']['code']} {$product['item']['name']} x {$quantity}";
        }

        return [$items, $summary];
    }

    /**
     * Peringatan bila kueri pelanggan/departemen parsial, kosong-hasil, atau ambigu. Tanpa kueri = tidak ada peringatan.
     *
     * @param  list<string>  $warnings
     * @param  list<array<string, mixed>>  $candidates
     */
    protected function addMatchWarning(array &$warnings, string $status, ?string $query, string $label, string $hint, array $candidates = []): void
    {
        if ($query === null || trim($query) === '') {
            return;
        }

        if ($status === 'partial') {
            $warnings[] = "{$label} \"{$query}\" tidak cocok persis; kandidat terdekat {$this->formatCandidateNames($candidates)}. {$hint}";
        } elseif ($status === 'ambiguous') {
            $warnings[] = "{$label} \"{$query}\" ditemukan lebih dari satu. {$hint}";
        } elseif ($status === 'missing') {
            $warnings[] = "{$label} \"{$query}\" tidak ditemukan di cabang Anda. {$hint}";
        }
    }

    /**
     * Format maksimum 3 nama kandidat sebagai daftar string berkutip untuk pesan peringatan.
     *
     * @param  list<array<string, mixed>>  $candidates
     */
    protected function formatCandidateNames(array $candidates): string
    {
        $quoted = [];

        foreach (array_slice($candidates, 0, self::CANDIDATE_LIMIT) as $candidate) {
            if (isset($candidate['label']) && is_string($candidate['label'])) {
                $label = $candidate['label'];
            } else {
                $code = isset($candidate['code']) && is_string($candidate['code']) && $candidate['code'] !== '' ? $candidate['code'] . ' ' : '';
                $label = $code . (string) ($candidate['name'] ?? '');
            }

            $quoted[] = '"' . $label . '"';
        }

        return implode(', ', $quoted);
    }

    /**
     * Pola LIKE dengan wildcard di-escape (addcslashes).
     */
    protected function likePattern(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /**
     * Ambil kecocokan persis (kolom sama dengan term) lalu, bila kosong, LIKE aman.
     * Flag `exact` membedakan kecocokan persis dari kandidat LIKE parsial.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $base
     * @param  string|list<string>  $columns
     * @return array{rows: list<TModel>, exact: bool}
     */
    private function matchRows(Builder $base, string|array $columns, string $term): array
    {
        $columns = (array) $columns;

        $exact = (clone $base)
            ->where(function (Builder $q) use ($columns, $term): void {
                foreach ($columns as $column) {
                    $q->orWhere($column, $term);
                }
            })
            ->orderBy('id')
            ->limit(self::MATCH_LIMIT)
            ->get()
            ->all();

        if ($exact !== []) {
            return ['rows' => $exact, 'exact' => true];
        }

        $pattern = $this->likePattern($term);
        $partial = (clone $base)
            ->where(function (Builder $q) use ($columns, $pattern): void {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', $pattern);
                }
            })
            ->orderBy('id')
            ->limit(self::CANDIDATE_LIMIT)
            ->get()
            ->all();

        return ['rows' => $partial, 'exact' => false];
    }

    /**
     * Hanya kecocokan persis tunggal yang `found`. LIKE tunggal menjadi `partial` (tanpa item),
     * dan >1 baris tetap `ambiguous`. Keduanya menyertakan kandidat untuk peringatan.
     *
     * @param  list<Model>  $matches
     * @param  callable(Model): array<string, mixed>  $project
     * @return array{status: 'found'|'missing'|'ambiguous'|'partial', item: array<string, mixed>|null, candidates: list<array<string, mixed>>}
     */
    private function singleMatch(array $matches, bool $isExact, callable $project): array
    {
        if ($matches === []) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
        }

        if (count($matches) > 1) {
            $candidates = array_map($project, array_slice($matches, 0, self::CANDIDATE_LIMIT));

            return ['status' => 'ambiguous', 'item' => null, 'candidates' => $candidates];
        }

        if (! $isExact) {
            return ['status' => 'partial', 'item' => null, 'candidates' => [$project($matches[0])]];
        }

        return ['status' => 'found', 'item' => $project($matches[0]), 'candidates' => []];
    }

    /**
     * Angka sebagai string desimal polos dengan skala tertentu. Null bila bukan angka sah.
     */
    private function plainDecimal(mixed $value, int $scale): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.' . $scale . 'F', (float) $value), '0'), '.');
        }

        if (! is_string($value) || ! preg_match('/^\d{1,15}(\.\d{1,' . $scale . '})?$/', $value)) {
            return null;
        }

        return $value;
    }
}
