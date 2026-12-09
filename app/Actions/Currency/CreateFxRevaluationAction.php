<?php

namespace App\Actions\Currency;

use App\Actions\Currency\Concerns\ResolvesFxRevaluationCompany;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Models\FxRevaluation;
use App\Services\Currency\FxRevaluationCalculator;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Membuat revaluasi draft beserta baris snapshot (T2A-PR5, #1031). Jurnal belum dibuat di tahap ini.
 */
class CreateFxRevaluationAction
{
    use ResolvesFxRevaluationCompany;

    private const DOCUMENT_TYPE = 'fx_revaluation';

    private const PREFIX = 'FXR';

    public function __construct(
        private readonly FxRevaluationCalculator $calculator,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    /**
     * @param  array{revaluation_date: string, branch_id: int|null, reverse_date?: string|null, auto_reverse?: bool, notes?: string|null}  $data
     */
    public function execute(array $data): FxRevaluation
    {
        $branchId = $data['branch_id'] ?? null;
        $revaluationDate = $data['revaluation_date'];
        $companyId = $this->companyIdForRevaluation($branchId);

        return TransactionRetrier::run(function () use ($data, $branchId, $revaluationDate, $companyId): FxRevaluation {
            $this->assertNoOpenRevaluation($branchId, $revaluationDate, $companyId);

            $result = $this->calculator->calculate($revaluationDate, $branchId, $companyId);

            if ($result['lines'] === []) {
                throw ApiErrorException::translated(422, 'fx.revaluation_no_lines', 'fx.revaluation_no_lines');
            }

            $date = Carbon::parse($revaluationDate);
            $revaluation = FxRevaluation::query()->create([
                'revaluation_number' => $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    prefix: self::PREFIX,
                    branchId: $branchId,
                    date: $date,
                    companyId: $companyId,
                    existingModel: FxRevaluation::class,
                    numberColumn: 'revaluation_number',
                ),
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'fiscal_year_id' => $this->fiscalYearIdForDate($revaluationDate),
                'revaluation_date' => $revaluationDate,
                'reverse_date' => $data['reverse_date'] ?? null,
                'auto_reverse' => (bool) ($data['auto_reverse'] ?? false),
                'status' => FxRevaluation::STATUS_DRAFT,
                'total_unrealized_gain' => $result['total_unrealized_gain'],
                'total_unrealized_loss' => $result['total_unrealized_loss'],
                'net_unrealized_fx' => $result['net_unrealized_fx'],
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $revaluation->lines()->createMany($result['lines']);

            return $revaluation->load('lines');
        });
    }

    /**
     * Satu revaluasi aktif (draft/posted) per tanggal lintas cakupan. Sudah reversed tidak menghalangi.
     *
     * - Global (cabang null): tolak bila ada revaluasi aktif APA PUN pada tanggal itu.
     * - Cabang X: tolak bila ada revaluasi aktif dengan branch_id X ATAU branch_id null (global).
     *
     * `where` (bukan whereDate) agar indeks ['branch_id', 'revaluation_date'] tetap terpakai.
     */
    private function assertNoOpenRevaluation(?int $branchId, string $revaluationDate, ?int $companyId): void
    {
        $exists = FxRevaluation::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->where('revaluation_date', $revaluationDate)
            ->whereIn('status', [FxRevaluation::STATUS_DRAFT, FxRevaluation::STATUS_POSTED])
            ->when(
                $branchId !== null,
                fn ($query) => $query->where(fn ($scope) => $scope
                    ->where('branch_id', $branchId)
                    ->orWhereNull('branch_id')),
            )
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            throw ApiErrorException::translated(422, 'fx.revaluation_duplicate_open', 'fx.revaluation_duplicate_open');
        }
    }
}
