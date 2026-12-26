<?php

namespace App\Http\Controllers\Accounting;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * API keyset cursor skala GL (T9C-PR1, #1685).
 *
 * Tidak memakai `OFFSET`: halaman berikutnya ditentukan dari tuple posisi terakhir
 * (`(entry_date, journal_entry_id, journal_entry_line_id)` untuk baris jurnal dan
 * `(moved_at, id)` untuk mutasi stok) sehingga stabil pada tabel 50 juta baris.
 */
class GlScaleCursorController extends Controller
{
    use ResolvesCompanyScope;

    public function journalLines(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $validated = $request->validate([
            'book_code' => ['nullable', 'string', 'max:24'],
            'account_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'cursor_date' => ['nullable', 'date_format:Y-m-d'],
            'cursor_entry_id' => ['nullable', 'integer', 'min:1'],
            'cursor_line_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = $this->resolvePerPage($request);
        $bookCode = BookQueryScope::normalizeBookCode($validated['book_code'] ?? null);

        $cursorDate = $validated['cursor_date'] ?? null;
        $cursorEntryId = isset($validated['cursor_entry_id']) ? (int) $validated['cursor_entry_id'] : null;
        $cursorLineId = isset($validated['cursor_line_id']) ? (int) $validated['cursor_line_id'] : null;

        $cursorParts = array_filter(
            [$cursorDate, $cursorEntryId, $cursorLineId],
            static fn (mixed $value): bool => $value !== null,
        );

        if (count($cursorParts) > 0 && count($cursorParts) < 3) {
            throw ValidationException::withMessages([
                'cursor' => 'cursor_date, cursor_entry_id, and cursor_line_id must be provided together.',
            ]);
        }

        $columns = [
            'journal_entry_lines.id as line_id',
            'journal_entry_lines.journal_entry_id as entry_id',
            'journal_entry_lines.account_id',
            'journal_entry_lines.branch_id',
            'journal_entry_lines.department_id',
            'journal_entry_lines.debit',
            'journal_entry_lines.credit',
            'journal_entry_lines.memo',
            'journal_entries.entry_number',
            'journal_entries.entry_date',
            'journal_entries.status',
            'journal_entries.book_code',
            'journal_entries.description',
        ];

        /** @return array<string, mixed> */
        $mapRow = static fn (stdClass $row): array => [
            'id' => (int) $row->line_id,
            'journal_entry_id' => (int) $row->entry_id,
            'entry_number' => $row->entry_number,
            'entry_date' => (string) $row->entry_date,
            'status' => $row->status,
            'book_code' => $row->book_code,
            'description' => $row->description,
            'account_id' => (int) $row->account_id,
            'branch_id' => $row->branch_id !== null ? (int) $row->branch_id : null,
            'department_id' => $row->department_id !== null ? (int) $row->department_id : null,
            'debit' => (string) $row->debit,
            'credit' => (string) $row->credit,
            'memo' => $row->memo,
        ];

        /** @return array<string, int|string> */
        $buildNextCursor = static fn (stdClass $lastRow): array => [
            'cursor_date' => (string) $lastRow->entry_date,
            'cursor_entry_id' => (int) $lastRow->entry_id,
            'cursor_line_id' => (int) $lastRow->line_id,
        ];

        // Pilih entry lebih dulu lewat subquery terurut + LIMIT pada indeks entry
        // (menghindari filesort semua baris join sebelum LIMIT). Jendela entry diperbesar
        // bila filter baris/cursor menyisakan kurang dari per_page baris dan jendela penuh,
        // sehingga baris maupun has_more selalu identik dengan query referensi penuh.
        $buildLinesQuery = fn (Builder $entriesSub): Builder => DB::table('journal_entry_lines')
            ->joinSub(
                $entriesSub,
                'journal_entries',
                'journal_entries.id',
                '=',
                'journal_entry_lines.journal_entry_id',
            )
            ->when(
                isset($validated['account_id']),
                static fn ($inner) => $inner->where('journal_entry_lines.account_id', (int) $validated['account_id']),
            )
            ->when(
                isset($validated['branch_id']),
                static fn ($inner) => $inner->where('journal_entry_lines.branch_id', (int) $validated['branch_id']),
            )
            ->when(
                $cursorDate !== null && $cursorEntryId !== null && $cursorLineId !== null,
                function ($inner) use ($cursorDate, $cursorEntryId, $cursorLineId): void {
                    $inner->where(function ($outer) use ($cursorDate, $cursorEntryId, $cursorLineId): void {
                        $outer->where('journal_entries.entry_date', '>', $cursorDate)
                            ->orWhere(function ($sameDate) use ($cursorDate, $cursorEntryId): void {
                                $sameDate->where('journal_entries.entry_date', '=', $cursorDate)
                                    ->where('journal_entries.id', '>', $cursorEntryId);
                            })
                            ->orWhere(function ($sameEntry) use ($cursorDate, $cursorEntryId, $cursorLineId): void {
                                $sameEntry->where('journal_entries.entry_date', '=', $cursorDate)
                                    ->where('journal_entries.id', '=', $cursorEntryId)
                                    ->where('journal_entry_lines.id', '>', $cursorLineId);
                            });
                    });
                },
            )
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_entry_lines.id');

        $entryLimit = max(2 * $perPage, $perPage + 10);

        while (true) {
            $entriesSub = $this->journalLinesEntriesSubquery($companyId, $bookCode, $validated, $cursorDate, $entryLimit);
            $rows = $buildLinesQuery($entriesSub)->limit($perPage + 1)->get($columns);

            if ($rows->count() > $perPage) {
                $hasMore = true;
                break;
            }

            $windowCount = (int) DB::query()->fromSub($entriesSub, 'journal_entry_window_count')->count();
            if ($windowCount < $entryLimit) {
                $hasMore = false;
                break;
            }

            $entryLimit *= 4;
        }

        $rows = $rows->slice(0, $perPage)->values();

        $data = $rows->map($mapRow)->values()->all();

        $lastRow = $rows->last();

        return response()->json([
            'data' => $data,
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $lastRow !== null ? $buildNextCursor($lastRow) : null,
            ],
        ]);
    }

    public function stockMovements(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $validated = $request->validate([
            'product_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'cursor_date' => ['nullable', 'string', 'max:32'],
            'cursor_moved_at' => ['nullable', 'string', 'max:32'],
            'cursor_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $this->abortUnlessWarehouseInCompanyScope($request, $warehouseId);

        $perPage = $this->resolvePerPage($request);

        $cursorMovedAt = $validated['cursor_date'] ?? $validated['cursor_moved_at'] ?? null;
        $cursorId = isset($validated['cursor_id']) ? (int) $validated['cursor_id'] : null;

        if (($cursorMovedAt === null) !== ($cursorId === null)) {
            throw ValidationException::withMessages([
                'cursor' => 'cursor_date and cursor_id must be provided together.',
            ]);
        }

        $query = DB::table('stock_movements')
            ->tap(static fn ($inner) => CompanyQueryScope::applyColumn(
                $inner,
                'stock_movements.company_id',
                $companyId,
            ))
            ->when(
                isset($validated['product_id']),
                static fn ($inner) => $inner->where('stock_movements.product_id', (int) $validated['product_id']),
            )
            ->when(
                $warehouseId !== null,
                static fn ($inner) => $inner->where('stock_movements.warehouse_id', $warehouseId),
            )
            ->when(
                isset($validated['start_date']),
                static fn ($inner) => $inner->where(
                    'stock_movements.moved_at',
                    '>=',
                    $validated['start_date'] . ' 00:00:00',
                ),
            )
            ->when(
                isset($validated['end_date']),
                static fn ($inner) => $inner->where(
                    'stock_movements.moved_at',
                    '<=',
                    $validated['end_date'] . ' 23:59:59',
                ),
            );

        if ($cursorMovedAt !== null && $cursorId !== null) {
            $query->where(function ($outer) use ($cursorMovedAt, $cursorId): void {
                $outer->where('stock_movements.moved_at', '>', $cursorMovedAt)
                    ->orWhere(function ($sameTimestamp) use ($cursorMovedAt, $cursorId): void {
                        $sameTimestamp->where('stock_movements.moved_at', '=', $cursorMovedAt)
                            ->where('stock_movements.id', '>', $cursorId);
                    });
            });
        }

        $query
            ->orderBy('stock_movements.moved_at')
            ->orderBy('stock_movements.id');

        $columns = [
            'stock_movements.id',
            'stock_movements.company_id',
            'stock_movements.product_id',
            'stock_movements.warehouse_id',
            'stock_movements.warehouse_bin_id',
            'stock_movements.movement_type',
            'stock_movements.quantity_in',
            'stock_movements.quantity_out',
            'stock_movements.balance_after',
            'stock_movements.unit_cost',
            'stock_movements.average_cost_after',
            'stock_movements.reference_type',
            'stock_movements.reference_id',
            'stock_movements.reference_number',
            'stock_movements.notes',
            'stock_movements.moved_at',
            'stock_movements.created_by',
            'stock_movements.created_at',
            'stock_movements.updated_at',
        ];

        $mapRow = static fn (object $row): array => [
            'id' => (int) $row->id,
            'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
            'product_id' => (int) $row->product_id,
            'warehouse_id' => (int) $row->warehouse_id,
            'warehouse_bin_id' => $row->warehouse_bin_id !== null ? (int) $row->warehouse_bin_id : null,
            'movement_type' => $row->movement_type,
            'quantity_in' => (string) $row->quantity_in,
            'quantity_out' => (string) $row->quantity_out,
            'balance_after' => (string) $row->balance_after,
            'unit_cost' => $row->unit_cost !== null ? (string) $row->unit_cost : null,
            'average_cost_after' => $row->average_cost_after !== null ? (string) $row->average_cost_after : null,
            'reference_type' => $row->reference_type,
            'reference_id' => $row->reference_id !== null ? (int) $row->reference_id : null,
            'reference_number' => $row->reference_number,
            'notes' => $row->notes,
            'moved_at' => (string) $row->moved_at,
            'created_by' => $row->created_by !== null ? (int) $row->created_by : null,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            'updated_at' => $row->updated_at !== null ? (string) $row->updated_at : null,
        ];

        $buildNextCursor = static fn (object $lastRow): array => [
            'cursor_date' => (string) $lastRow->moved_at,
            'cursor_id' => (int) $lastRow->id,
        ];

        return $this->paginateKeyset($query, $perPage, $columns, $mapRow, $buildNextCursor);
    }

    /**
     * Subquery entry terurut `(entry_date, id)` dengan `LIMIT $entryLimit`.
     * Untuk perusahaan default, `company_id = ? OR company_id IS NULL` dipecah menjadi dua
     * cabang indeks terurut lalu UNION ALL + limit jendela agar predikat `OR company_id IS NULL`
     * tidak memicu full filesort atas seluruh jurnal, namun tetap mempertahankan semantik
     * `CompanyQueryScope` (baris `company_id IS NULL` hanya ikut untuk perusahaan default).
     *
     * @param  array<string, mixed>  $validated
     */
    private function journalLinesEntriesSubquery(
        ?int $companyId,
        string $bookCode,
        array $validated,
        ?string $cursorDate,
        int $entryLimit,
    ): Builder {
        $entryColumns = ['id', 'entry_date', 'entry_number', 'status', 'book_code', 'description'];

        $applyEntryFilters = static function (Builder $query) use ($companyId, $bookCode, $validated, $cursorDate): void {
            $query->where('journal_entries.status', 'posted')
                ->tap(static fn ($inner) => BookQueryScope::apply($inner, 'journal_entries.book_code', $companyId, $bookCode))
                ->when(
                    isset($validated['start_date']),
                    static fn ($inner) => $inner->where('journal_entries.entry_date', '>=', $validated['start_date']),
                )
                ->when(
                    isset($validated['end_date']),
                    static fn ($inner) => $inner->where('journal_entries.entry_date', '<=', $validated['end_date']),
                )
                ->when(
                    $cursorDate !== null,
                    static fn ($inner) => $inner->where('journal_entries.entry_date', '>=', $cursorDate),
                );
        };

        $isDefaultCompany = $companyId !== null
            && $companyId === app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($companyId === null || ! $isDefaultCompany) {
            $query = DB::table('journal_entries');
            $applyEntryFilters($query);

            if ($companyId !== null) {
                $query->where('journal_entries.company_id', $companyId);
            }

            return $query->select($entryColumns)
                ->orderBy('entry_date')
                ->orderBy('id')
                ->limit($entryLimit);
        }

        $owned = DB::table('journal_entries');
        $applyEntryFilters($owned);
        $owned->where('journal_entries.company_id', $companyId)
            ->select($entryColumns)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->limit($entryLimit);

        $legacyNull = DB::table('journal_entries');
        $applyEntryFilters($legacyNull);
        $legacyNull->whereNull('journal_entries.company_id')
            ->select($entryColumns)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->limit($entryLimit);

        return DB::query()->fromSub($owned->unionAll($legacyNull), 'company_entry_union')
            ->select($entryColumns)
            ->orderBy('entry_date')
            ->orderBy('id')
            ->limit($entryLimit);
    }

    private function resolvePerPage(Request $request): int
    {
        $raw = $request->query('per_page');

        if (! is_numeric($raw)) {
            return 100;
        }

        return max(1, min(500, (int) $raw));
    }

    /**
     * Ambil satu halaman keyset: baca `$perPage + 1` baris untuk mengetahui apakah masih ada halaman
     * berikutnya (tanpa `COUNT(*)` maupun `OFFSET`), lalu bentuk envelope `data` + `meta` yang seragam.
     *
     * `$query` wajib sudah memuat filter, kondisi cursor, dan `ORDER BY` kunci keyset.
     *
     * @param  list<string>  $columns
     * @param  callable(object): array<string, mixed>  $mapRow  Membentuk satu baris respons dari baris DB.
     * @param  callable(object): array<string, int|string>  $buildNextCursor  Menerima baris terakhir halaman ini.
     */
    private function paginateKeyset(
        Builder $query,
        int $perPage,
        array $columns,
        callable $mapRow,
        callable $buildNextCursor,
    ): JsonResponse {
        $rows = $query->limit($perPage + 1)->get($columns);

        $hasMore = $rows->count() > $perPage;

        if ($hasMore) {
            $rows = $rows->slice(0, $perPage)->values();
        }

        $data = $rows->map($mapRow)->values()->all();

        $lastRow = $rows->last();

        return response()->json([
            'data' => $data,
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $lastRow !== null ? $buildNextCursor($lastRow) : null,
            ],
        ]);
    }
}
