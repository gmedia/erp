<?php

namespace App\Http\Requests\Concerns;

use App\Support\Access\BranchScopeResolver;
use Illuminate\Contracts\Validation\Validator as ContractsValidator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Pemeriksaan mata uang alokasi (T2A-PR4, #1020): setiap dokumen yang dialokasikan harus memakai
 * mata uang yang sama dengan receipt/payment. Dipakai bersama oleh AR Receipt dan AP Payment.
 *
 * Tidak melempar exception di sini; pelanggaran menjadi error validasi dengan kunci
 * `fx.allocation_currency_mismatch` agar konsisten dengan kontrak 422 lainnya.
 */
trait ValidatesAllocationCurrencyMatch
{
    /**
     * Mata uang tersimpan dokumen dari route model (Update). Store tidak punya route model -> IDR.
     */
    protected function storedCurrency(string $routeParameter): string
    {
        $document = $this->route($routeParameter);

        return $document instanceof Model
            ? (string) ($document->getAttribute('currency') ?? 'IDR')
            : 'IDR';
    }

    /**
     * Mata uang dokumen alokasi, dibatasi cabang user (B5). Dokumen di luar cabang dianggap tidak ada
     * (null) agar probe ID lintas cabang tidak membocorkan keberadaan/mata uangnya.
     *
     * @param  class-string<Model>  $modelClass
     */
    protected function scopedDocumentCurrency(string $modelClass, int $documentId): ?string
    {
        $currency = $this->scopedDocumentQuery($modelClass, $documentId)->value('currency');

        return is_string($currency) ? $currency : null;
    }

    /**
     * Query dokumen alokasi yang sudah dibatasi cabang user (ZERO cross-branch oracle).
     *
     * @param  class-string<Model>  $modelClass
     * @return Builder<Model>
     */
    protected function scopedDocumentQuery(string $modelClass, int $documentId): Builder
    {
        // Sumber kebenaran cabang: BranchScopeResolver (employment user), bukan kolom users.branch_id.
        $branchId = app(BranchScopeResolver::class)->resolve($this->user(), null);

        return app(BranchScopeResolver::class)->applyScope(
            $modelClass::query()->whereKey($documentId),
            $branchId,
            $modelClass,
        );
    }

    /**
     * B4: ganti mata uang tanpa payload allocations -> alokasi tersimpan wajib sama mata uangnya.
     * $storedDocumentIds = ID dokumen (invoice/bill) pada alokasi tersimpan; $modelClass = dokumen tsb.
     *
     * @param  class-string<Model>  $modelClass
     * @param  iterable<int, int|string>  $storedDocumentIds
     */
    protected function validateStoredAllocationCurrency(
        ContractsValidator $validator,
        ?Model $document,
        string $modelClass,
        iterable $storedDocumentIds,
    ): void {
        if ($document === null || $this->has('allocations') || ! $this->has('currency') || ! is_string($this->input('currency'))) {
            return;
        }

        $this->validateAllocationCurrencies(
            $validator,
            strtoupper(trim((string) $this->input('currency'))),
            $storedDocumentIds,
            fn (int $documentId): ?string => $this->scopedDocumentCurrency($modelClass, $documentId),
            'currency',
        );
    }

    /**
     * @param  iterable<int, int|string>  $documentIds  ID dokumen yang dialokasikan (per baris)
     * @param  callable(int): ?string  $currencyOf  Mengembalikan mata uang dokumen (null bila tidak ditemukan)
     */
    protected function validateAllocationCurrencies(
        ContractsValidator $validator,
        string $headerCurrency,
        iterable $documentIds,
        callable $currencyOf,
        string $attributePrefix,
    ): void {
        $expected = strtoupper(trim($headerCurrency));

        foreach ($documentIds as $index => $documentId) {
            $currency = $currencyOf((int) $documentId);

            if ($currency !== null && strtoupper($currency) !== $expected) {
                $validator->errors()->add(
                    "{$attributePrefix}.{$index}",
                    __('fx.allocation_currency_mismatch'),
                );
            }
        }
    }
}
