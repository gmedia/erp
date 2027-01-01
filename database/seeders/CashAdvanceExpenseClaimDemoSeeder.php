<?php

namespace Database\Seeders;

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\CashAdvance;
use App\Models\Employment;
use App\Models\ExpenseCategory;
use App\Models\ExpenseClaim;
use Database\Seeders\Concerns\BuildsFxTreasuryDemoData;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Uang muka dan klaim biaya karyawan untuk seluruh stage workflow (#1161).
 *
 * Uang muka: draf, menunggu persetujuan, disetujui, dicairkan, sebagian diselesaikan,
 * diselesaikan, dibatalkan. Klaim: draf, menunggu persetujuan, disetujui, diposting (standalone,
 * menunggu pembayaran), dibayar, ditolak, dibatalkan. Dua klaim terhubung ke uang muka (sebagian
 * diselesaikan dan diselesaikan); sesuai `PostExpenseClaimAction`, penyelesaian uang muka tanpa
 * kelebihan reimburse langsung berstatus `paid` dengan `excess_return_amount` = sisa uang muka.
 * Kepemilikan klaim terhubung selalu mengikuti karyawan pada uang muka.
 *
 * Dokumen yang masih actionable (draf, menunggu persetujuan, disetujui) berada di bulan berjalan
 * (tahun fiskal terbuka) dan dimiliki karyawan NON-Admin agar Admin dapat menyetujui/memposting
 * tanpa terhalang pemisahan tugas. Alur persetujuan aktif beserta `approval_requests` untuk
 * dokumen yang sudah diajukan di-seed idempoten, sehingga submit/approve lulus tanpa 422.
 *
 * Seeder hanya mencatat dokumen: tidak membuat jurnal, sehingga kolom jurnal tetap kosong dan
 * saldo buku besar demo tidak berubah. Idempoten: kunci nomor dokumen.
 */
class CashAdvanceExpenseClaimDemoSeeder extends Seeder
{
    use BuildsFxTreasuryDemoData;

    private const SCALE = 2;

    /**
     * @var array<string, array{status: string, month: int, day: int, amount: string, settled: string, returned: string, purpose: string}>
     */
    private const ADVANCES = [
        'draft' => ['status' => CashAdvance::STATUS_DRAFT, 'month' => 12, 'day' => 5, 'amount' => '2500000.00', 'settled' => '0.00', 'returned' => '0.00', 'purpose' => 'Uang muka perjalanan dinas ke Surabaya untuk survei lokasi pelanggan'],
        'pending' => ['status' => CashAdvance::STATUS_PENDING_APPROVAL, 'month' => 12, 'day' => 4, 'amount' => '4000000.00', 'settled' => '0.00', 'returned' => '0.00', 'purpose' => 'Uang muka pameran produk di Jakarta Convention Center'],
        'approved' => ['status' => CashAdvance::STATUS_APPROVED, 'month' => 12, 'day' => 2, 'amount' => '3000000.00', 'settled' => '0.00', 'returned' => '0.00', 'purpose' => 'Uang muka pelatihan karyawan di Bandung'],
        'disbursed' => ['status' => CashAdvance::STATUS_DISBURSED, 'month' => 10, 'day' => 20, 'amount' => '5000000.00', 'settled' => '0.00', 'returned' => '0.00', 'purpose' => 'Uang muka kunjungan audit cabang Semarang'],
        'partial' => ['status' => CashAdvance::STATUS_PARTIALLY_SETTLED, 'month' => 9, 'day' => 8, 'amount' => '3000000.00', 'settled' => '2250000.00', 'returned' => '0.00', 'purpose' => 'Uang muka instalasi perangkat jaringan di kantor cabang Medan'],
        'settled' => ['status' => CashAdvance::STATUS_SETTLED, 'month' => 7, 'day' => 14, 'amount' => '4000000.00', 'settled' => '3500000.00', 'returned' => '500000.00', 'purpose' => 'Uang muka rapat koordinasi regional di Yogyakarta'],
        'cancelled' => ['status' => CashAdvance::STATUS_CANCELLED, 'month' => 8, 'day' => 5, 'amount' => '1500000.00', 'settled' => '0.00', 'returned' => '0.00', 'purpose' => 'Uang muka perjalanan dinas Makassar yang dibatalkan karena jadwal berubah'],
    ];

    /**
     * Baris klaim: [kode kategori, uraian, nominal].
     *
     * @var array<string, array{status: string, month: int, day: int, advance: string|null, employee: int, notes: string, lines: list<array{0: string, 1: string, 2: string}>}>
     */
    private const CLAIMS = [
        'draft' => ['status' => ExpenseClaim::STATUS_DRAFT, 'month' => 12, 'day' => 4, 'advance' => null, 'employee' => 0, 'notes' => 'Klaim biaya operasional kunjungan pelanggan awal bulan', 'lines' => [['BBM-KND', 'Bahan bakar kendaraan operasional', '350000.00'], ['PARKIR-TOL', 'Tol dan parkir kunjungan pelanggan', '185000.00']]],
        'pending' => ['status' => ExpenseClaim::STATUS_PENDING_APPROVAL, 'month' => 12, 'day' => 4, 'advance' => null, 'employee' => 1, 'notes' => 'Klaim konsumsi rapat bulanan dan kebutuhan kantor', 'lines' => [['KONSUM-RPT', 'Konsumsi rapat bulanan divisi', '1250000.00'], ['ATK-KNT', 'Pembelian alat tulis kantor', '420000.00']]],
        'approved' => ['status' => ExpenseClaim::STATUS_APPROVED, 'month' => 12, 'day' => 3, 'advance' => null, 'employee' => 2, 'notes' => 'Klaim pengiriman dokumen kontrak ke pelanggan luar kota', 'lines' => [['PENG-KRM', 'Biaya kurir dokumen kontrak', '275000.00'], ['PENG-KRM', 'Biaya pengiriman paket produk', '460000.00']]],
        'posted' => ['status' => ExpenseClaim::STATUS_POSTED, 'month' => 10, 'day' => 14, 'advance' => null, 'employee' => 3, 'notes' => 'Klaim perjalanan dinas lokal sudah diposting dan menunggu pembayaran', 'lines' => [['BBM-KND', 'Bahan bakar kendaraan perjalanan dinas', '650000.00'], ['PARKIR-TOL', 'Tol dan parkir perjalanan dinas', '240000.00'], ['KONSUM-RPT', 'Konsumsi tim selama perjalanan dinas', '1300000.00']]],
        'paid' => ['status' => ExpenseClaim::STATUS_PAID, 'month' => 7, 'day' => 22, 'advance' => 'settled', 'employee' => 4, 'notes' => 'Penyelesaian uang muka rapat koordinasi regional Yogyakarta', 'lines' => [['KONSUM-RPT', 'Konsumsi rapat koordinasi regional', '1900000.00'], ['BBM-KND', 'Bahan bakar perjalanan pulang pergi', '780000.00'], ['PARKIR-TOL', 'Tol dan parkir perjalanan', '240000.00'], ['PENG-KRM', 'Biaya kurir dokumen hasil rapat', '480000.00'], ['ATK-KNT', 'Alat tulis dan cetak materi rapat', '100000.00']]],
        'rejected' => ['status' => ExpenseClaim::STATUS_REJECTED, 'month' => 8, 'day' => 27, 'advance' => null, 'employee' => 5, 'notes' => 'Klaim perlengkapan pantry tanpa bukti pembayaran', 'lines' => [['KEBERSIH', 'Perlengkapan pantry kantor', '285000.00']]],
        'cancelled' => ['status' => ExpenseClaim::STATUS_CANCELLED, 'month' => 6, 'day' => 10, 'advance' => null, 'employee' => 0, 'notes' => 'Klaim alat tulis kantor yang dibatalkan karena pengajuan ganda', 'lines' => [['ATK-KNT', 'Pembelian alat tulis kantor', '510000.00']]],
        'partial' => ['status' => ExpenseClaim::STATUS_PAID, 'month' => 9, 'day' => 19, 'advance' => 'partial', 'employee' => 0, 'notes' => 'Penyelesaian sebagian uang muka instalasi jaringan Medan, sisa uang muka dikembalikan', 'lines' => [['BBM-KND', 'Bahan bakar kendaraan tim instalasi', '650000.00'], ['PARKIR-TOL', 'Tol dan parkir selama instalasi', '240000.00'], ['KONSUM-RPT', 'Konsumsi tim instalasi', '1360000.00']]],
    ];

    public function run(): void
    {
        $this->resetDocumentCounters();
        $employments = $this->demoEmployments(6);

        if ($employments->isEmpty()) {
            return;
        }

        $approvalFlows = $this->seedApprovalFlows();
        $advances = [];

        foreach (array_values(self::ADVANCES) as $index => $definition) {
            $employment = $employments[$index % $employments->count()];
            $advances[array_keys(self::ADVANCES)[$index]] = $this->seedAdvance($definition, $employment, $approvalFlows[CashAdvance::class]);
        }

        foreach (self::CLAIMS as $definition) {
            $advance = $definition['advance'] === null ? null : $advances[$definition['advance']];
            $employment = $advance === null
                ? $employments[$definition['employee'] % $employments->count()]
                : $this->employmentOf($advance, $employments);
            $this->seedClaim($definition, $employment, $advance, $approvalFlows[ExpenseClaim::class]);
        }
    }

    /**
     * Klaim terhubung selalu mengikuti karyawan dan penempatan pada uang muka (B-ownership):
     * `ExpenseClaimController` dan `PostExpenseClaimAction` menolak kepemilikan yang berbeda.
     *
     * @param  Collection<int, Employment>  $employments
     */
    private function employmentOf(CashAdvance $advance, Collection $employments): Employment
    {
        return $employments->firstWhere('employee_id', $advance->employee_id)
            ?? Employment::query()->with('employee:id,user_id')->where('is_current', true)
                ->where('employee_id', $advance->employee_id)->firstOrFail();
    }

    /**
     * Alur persetujuan aktif satu tahap per tipe dokumen (idempoten, kunci `code`). Tanpa alur ini
     * `SubmitCashAdvanceAction`/`SubmitExpenseClaimAction` menjawab 422 `treasury.approval_flow_missing`.
     * Penyetuju: akun Admin demo, yang bukan pembuat maupun karyawan pemohon pada dokumen demo.
     *
     * @return array<class-string<Model>, array{flow: ApprovalFlow, step: ApprovalFlowStep}>
     */
    private function seedApprovalFlows(): array
    {
        $approverId = $this->demoAdminUserId();
        $flows = [];

        foreach ([
            CashAdvance::class => ['cash_advance_default', 'Persetujuan Uang Muka Karyawan', 'Persetujuan satu tahap untuk uang muka karyawan.', 'Persetujuan Atasan Keuangan'],
            ExpenseClaim::class => ['expense_claim_default', 'Persetujuan Klaim Biaya Karyawan', 'Persetujuan satu tahap untuk klaim biaya karyawan.', 'Persetujuan Atasan Keuangan'],
        ] as $type => [$code, $name, $description, $stepName]) {
            // Master dibuat sebelum transaksi pertama; created_at hanya saat insert (idempoten).
            $isNew = ! ApprovalFlow::query()->where('code', $code)->exists();

            $flow = ApprovalFlow::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'approvable_type' => $type,
                    'description' => $description,
                    'is_active' => true,
                    'conditions' => null,
                    'created_by' => $approverId,
                ] + ($isNew ? ['created_at' => now()->subMonths(14)] : []),
            );

            $step = ApprovalFlowStep::query()->updateOrCreate(
                ['approval_flow_id' => $flow->id, 'step_order' => 1],
                ['name' => $stepName, 'approver_type' => 'user', 'approver_user_id' => $approverId],
            );

            $flows[$type] = ['flow' => $flow, 'step' => $step];
        }

        return $flows;
    }

    /**
     * Cerminan `approval_requests` + `approval_request_steps` untuk dokumen yang pernah diajukan,
     * konsisten dengan status dokumen (menunggu = pending, lanjut = approved, ditolak = rejected).
     *
     * @param  array{flow: ApprovalFlow, step: ApprovalFlowStep}  $approval
     */
    private function mirrorApproval(Model $document, string $requestStatus, array $approval, int $submittedBy, ?int $approverId, Carbon $date, ?string $comment = null): void
    {
        $submittedAt = $date->copy()->setTime(9, 30);
        $completedAt = $requestStatus === 'pending' ? null : $date->copy()->addDay()->setTime(10, 15);

        $request = ApprovalRequest::query()->updateOrCreate(
            ['approvable_type' => $document->getMorphClass(), 'approvable_id' => $document->getKey()],
            [
                'approval_flow_id' => $approval['flow']->id,
                'branch_id' => $document->getAttribute('branch_id'),
                'current_step_order' => 1,
                'status' => $requestStatus,
                'submitted_by' => $submittedBy,
                'submitted_at' => $submittedAt,
                'completed_at' => $completedAt,
            ],
        );

        $acted = $requestStatus !== 'pending';

        ApprovalRequestStep::query()->updateOrCreate(
            ['approval_request_id' => $request->id, 'approval_flow_step_id' => $approval['step']->id],
            [
                'step_order' => 1,
                'status' => $requestStatus === 'pending' ? 'pending' : $requestStatus,
                'acted_by' => $acted ? $approverId : null,
                'action' => $acted ? ($requestStatus === 'rejected' ? 'reject' : 'approve') : null,
                'comments' => $acted ? $comment : null,
                'acted_at' => $acted ? $completedAt : null,
            ],
        );

        $request->timestamps = false;
        $request->forceFill(['created_at' => $submittedAt, 'updated_at' => $completedAt ?? $submittedAt])->saveQuietly();
        $request->timestamps = true;
    }

    private function creatorOf(Employment $employment): ?int
    {
        return $employment->employee->user_id ?? $this->demoNonAdminUserId();
    }

    /**
     * @param  array{status: string, month: int, day: int, amount: string, settled: string, returned: string, purpose: string}  $definition
     * @param  array{flow: ApprovalFlow, step: ApprovalFlowStep}  $approval
     */
    private function seedAdvance(array $definition, Employment $employment, array $approval): CashAdvance
    {
        $date = $this->demoDate($definition['month'], $definition['day']);
        $creatorId = $this->creatorOf($employment);
        $status = $definition['status'];

        $advance = CashAdvance::query()->updateOrCreate(
            ['advance_number' => $this->nextDemoNumber('CA', $date)],
            [
                'employee_id' => $employment->employee_id,
                'branch_id' => $employment->branch_id,
                'company_id' => $employment->company_id,
                'department_id' => $employment->department_id,
                'request_date' => $date->toDateString(),
                'needed_date' => $date->copy()->addDays(5)->toDateString(),
                'currency' => 'IDR',
                'exchange_rate' => '1.000000',
                'amount' => $definition['amount'],
                'base_amount' => $definition['amount'],
                'settled_amount' => $definition['settled'],
                'returned_amount' => $definition['returned'],
                'purpose' => $definition['purpose'],
                'payment_account_id' => $this->demoAccountId('11110', $date->toDateString()),
                'status' => $status,
                'created_by' => $creatorId,
                ...$this->advanceLifecycle($status, $date, $creatorId),
            ],
        );

        $this->stampAt($advance, $date);

        $requestStatus = match ($status) {
            CashAdvance::STATUS_PENDING_APPROVAL => 'pending',
            CashAdvance::STATUS_DRAFT, CashAdvance::STATUS_CANCELLED => null,
            default => 'approved',
        };

        if ($requestStatus !== null && $creatorId !== null) {
            $this->mirrorApproval($advance, $requestStatus, $approval, $creatorId, $advance->approved_by, $date);
        }

        return $advance;
    }

    /**
     * @return array<string, mixed>
     */
    private function advanceLifecycle(string $status, Carbon $date, ?int $creatorId): array
    {
        $approved = [CashAdvance::STATUS_APPROVED, CashAdvance::STATUS_DISBURSED, CashAdvance::STATUS_PARTIALLY_SETTLED, CashAdvance::STATUS_SETTLED];
        $disbursed = [CashAdvance::STATUS_DISBURSED, CashAdvance::STATUS_PARTIALLY_SETTLED, CashAdvance::STATUS_SETTLED];

        return [
            'approved_by' => in_array($status, $approved, true) ? $this->demoApproverUserId($creatorId) : null,
            'disbursed_at' => in_array($status, $disbursed, true) ? $date->copy()->addDay()->setTime(10, 0) : null,
            'settled_at' => $status === CashAdvance::STATUS_SETTLED ? $date->copy()->addDays(14)->setTime(15, 0) : null,
            'rejection_reason' => null,
        ];
    }

    /**
     * @param  array{status: string, month: int, day: int, advance: string|null, employee: int, notes: string, lines: list<array{0: string, 1: string, 2: string}>}  $definition
     * @param  array{flow: ApprovalFlow, step: ApprovalFlowStep}  $approval
     */
    private function seedClaim(array $definition, Employment $employment, ?CashAdvance $advance, array $approval): void
    {
        $date = $this->demoDate($definition['month'], $definition['day']);
        $creatorId = $this->creatorOf($employment);
        $status = $definition['status'];
        $total = $this->linesTotal($definition['lines']);

        $claim = ExpenseClaim::query()->updateOrCreate(
            ['claim_number' => $this->nextDemoNumber('EXP', $date)],
            [
                'employee_id' => $advance->employee_id ?? $employment->employee_id,
                'cash_advance_id' => $advance?->id,
                'branch_id' => $advance->branch_id ?? $employment->branch_id,
                'company_id' => $advance->company_id ?? $employment->company_id,
                'department_id' => $advance->department_id ?? $employment->department_id,
                'claim_date' => $date->toDateString(),
                'currency' => 'IDR',
                'exchange_rate' => '1.000000',
                'total_amount' => $total,
                'base_total_amount' => $total,
                'excess_return_amount' => $this->excessReturn($advance, $total),
                'excess_reimburse_amount' => '0.00',
                'notes' => $definition['notes'],
                'status' => $status,
                'created_by' => $creatorId,
                ...$this->claimLifecycle($status, $date, $creatorId),
            ],
        );

        $this->replaceClaimLines($claim, $definition['lines'], $date, $advance->department_id ?? $employment->department_id);
        $this->stampAt($claim, $date);

        $requestStatus = match ($status) {
            ExpenseClaim::STATUS_PENDING_APPROVAL => 'pending',
            ExpenseClaim::STATUS_REJECTED => 'rejected',
            ExpenseClaim::STATUS_APPROVED, ExpenseClaim::STATUS_POSTED, ExpenseClaim::STATUS_PAID => 'approved',
            default => null,
        };

        if ($requestStatus !== null && $creatorId !== null) {
            $actorId = $requestStatus === 'rejected' ? $this->demoApproverUserId($creatorId) : $claim->approved_by;
            $this->mirrorApproval($claim, $requestStatus, $approval, $creatorId, $actorId, $date, $claim->rejection_reason);
        }
    }

    private function excessReturn(?CashAdvance $advance, string $total): string
    {
        // Penyelesaian uang muka tanpa kelebihan reimburse langsung `paid`; sisa uang muka dicatat
        // sebagai excess_return_amount (PostExpenseClaimAction). Klaim standalone tidak punya sisa.
        if ($advance === null) {
            return '0.00';
        }

        return bcsub((string) $advance->amount, $total, self::SCALE);
    }

    /**
     * @return array<string, mixed>
     */
    private function claimLifecycle(string $status, Carbon $date, ?int $creatorId): array
    {
        $approved = [ExpenseClaim::STATUS_APPROVED, ExpenseClaim::STATUS_POSTED, ExpenseClaim::STATUS_PAID];
        $posted = [ExpenseClaim::STATUS_POSTED, ExpenseClaim::STATUS_PAID];

        return [
            'approved_by' => in_array($status, $approved, true) ? $this->demoApproverUserId($creatorId) : null,
            'posted_at' => in_array($status, $posted, true) ? $date->copy()->addDays(2)->setTime(11, 0) : null,
            'paid_at' => $status === ExpenseClaim::STATUS_PAID ? $date->copy()->addDays(5)->setTime(14, 0) : null,
            'rejection_reason' => $status === ExpenseClaim::STATUS_REJECTED
                ? 'Bukti pembayaran belum dilampirkan, mohon lengkapi sebelum diajukan ulang'
                : null,
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     */
    private function linesTotal(array $lines): string
    {
        $total = '0.00';

        foreach ($lines as [, , $amount]) {
            $total = bcadd($total, $amount, self::SCALE);
        }

        return $total;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     */
    private function replaceClaimLines(ExpenseClaim $claim, array $lines, Carbon $date, ?int $departmentId): void
    {
        $categories = ExpenseCategory::query()->pluck('id', 'code');
        $claim->lines()->delete();

        foreach ($lines as [$code, $description, $amount]) {
            if (! isset($categories[$code])) {
                continue;
            }

            $claim->lines()->create([
                'expense_category_id' => $categories[$code],
                'department_id' => $departmentId,
                'expense_date' => $date->copy()->subDays(2)->toDateString(),
                'description' => $description,
                'amount' => $amount,
                'base_amount' => $amount,
            ]);
        }
    }
}
