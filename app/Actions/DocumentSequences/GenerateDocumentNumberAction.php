<?php

namespace App\Actions\DocumentSequences;

use App\Models\DocumentSequence;
use App\Support\Database\TransactionRetrier;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * Menghasilkan nomor dokumen berikutnya secara atomik.
 *
 * Urutan kunci: baris definisi (period_key = ALL) dikunci lebih dulu agar pembuatan
 * baris counter per periode terserialisasi. Keunikan definisi global (branch_id NULL)
 * ditegakkan oleh indeks `doc_seq_number_unique` melalui kolom generated `branch_scope_key`.
 */
class GenerateDocumentNumberAction
{
    public function execute(
        string $documentType,
        ?int $branchId = null,
        ?CarbonInterface $date = null,
        ?int $companyId = DocumentSequence::DEFAULT_COMPANY_ID,
    ): string {
        $moment = $date ?? Carbon::now();

        return TransactionRetrier::run(function () use ($documentType, $branchId, $moment, $companyId): string {
            $definition = $this->resolveDefinition($documentType, $branchId, $companyId, lock: true);
            $periodKey = $this->periodKey($definition, $moment);

            // Definisi `never` memakai satu baris counter (period_key = ALL), yang sudah terkunci di atas.
            $counter = $periodKey === DocumentSequence::PERIOD_ALL
                ? $definition
                : $this->lockOrCreatePeriodCounter($definition, $periodKey);

            $counter->last_number = $counter->last_number + 1;
            $counter->save();

            return $this->format($definition, $counter->last_number, $moment, $branchId);
        }, 'concurrency.conflict');
    }

    /**
     * Pratinjau nomor berikutnya tanpa mengubah last_number.
     */
    public function preview(
        string $documentType,
        ?int $branchId = null,
        ?CarbonInterface $date = null,
        ?int $companyId = DocumentSequence::DEFAULT_COMPANY_ID,
    ): string {
        $moment = $date ?? Carbon::now();
        $definition = $this->resolveDefinition($documentType, $branchId, $companyId);

        $lastNumber = DocumentSequence::query()
            ->where('company_id', $definition->company_id)
            ->where('branch_id', $definition->branch_id)
            ->where('document_type', $definition->document_type)
            ->where('period_key', $this->periodKey($definition, $moment))
            ->value('last_number') ?? 0;

        return $this->format($definition, (int) $lastNumber + 1, $moment, $branchId);
    }

    /**
     * Current-read dengan kunci baris. Baris periode baru dibuat hanya bila belum ada;
     * bila dua transaksi bersaing, pembuat kedua menerima 1062 lalu TransactionRetrier mengulang.
     */
    private function lockOrCreatePeriodCounter(DocumentSequence $definition, string $periodKey): DocumentSequence
    {
        $counter = DocumentSequence::query()
            ->where('company_id', $definition->company_id)
            ->where('branch_id', $definition->branch_id)
            ->where('document_type', $definition->document_type)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        if ($counter !== null) {
            return $counter;
        }

        DocumentSequence::query()->create([
            'company_id' => $definition->company_id,
            'branch_id' => $definition->branch_id,
            'document_type' => $definition->document_type,
            'period_key' => $periodKey,
            'prefix' => $definition->prefix,
            'format_pattern' => $definition->format_pattern,
            'reset_policy' => $definition->reset_policy,
            'padding' => $definition->padding,
            'last_number' => 0,
            'is_active' => true,
        ]);

        return DocumentSequence::query()
            ->where('company_id', $definition->company_id)
            ->where('branch_id', $definition->branch_id)
            ->where('document_type', $definition->document_type)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Cabang spesifik diutamakan; bila tidak ada, jatuh ke definisi global (branch_id NULL).
     */
    private function resolveDefinition(
        string $documentType,
        ?int $branchId,
        ?int $companyId,
        bool $lock = false,
    ): DocumentSequence {
        $candidates = array_values(array_unique([$branchId, null], SORT_REGULAR));

        foreach ($candidates as $candidateBranchId) {
            $query = DocumentSequence::query()
                ->active()
                ->where('company_id', $companyId)
                ->where('document_type', $documentType)
                ->where('period_key', DocumentSequence::PERIOD_ALL)
                ->where('branch_id', $candidateBranchId)
                ->orderBy('id');

            if ($lock) {
                $query->lockForUpdate();
            }

            $definition = $query->first();

            if ($definition !== null) {
                return $definition;
            }
        }

        throw (new ModelNotFoundException)->setModel(DocumentSequence::class, [$documentType]);
    }

    private function periodKey(DocumentSequence $definition, CarbonInterface $moment): string
    {
        return match ($definition->reset_policy) {
            'yearly' => $moment->format('Y'),
            'monthly' => $moment->format('Y-m'),
            default => DocumentSequence::PERIOD_ALL,
        };
    }

    private function format(DocumentSequence $definition, int $number, CarbonInterface $moment, ?int $branchId): string
    {
        return strtr($definition->format_pattern, [
            '{PREFIX}' => $definition->prefix,
            '{YYYY}' => $moment->format('Y'),
            '{MM}' => $moment->format('m'),
            '{BRANCH}' => (string) ($branchId ?? $definition->branch_id ?? ''),
            '{SEQ}' => str_pad((string) $number, $definition->padding, '0', STR_PAD_LEFT),
        ]);
    }
}
