<?php

namespace Database\Seeders;

use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use Database\Seeders\Concerns\BuildsFxTreasuryDemoData;
use Illuminate\Database\Seeder;

/**
 * Transaksi kas kecil untuk stage draf, diposting, dan dibatalkan (#1161).
 *
 * Draf (satu-satunya dokumen actionable) berada di bulan berjalan, dibuat oleh custodian non-Admin,
 * dan memakai kategori tanpa kewajiban kwitansi sehingga dapat diposting Admin tanpa 403/422.
 * Memakai dana `KK-PST-01` dari PettyCashSeeder. Saldo dana dihitung ulang dari transaksi
 * berstatus diposting (pengisian awal dan penggantian menambah, pengeluaran dan pengembalian
 * mengurangi), sehingga selalu konsisten dan idempoten. Seeder hanya mencatat dokumen: tidak
 * membuat jurnal, sehingga kolom jurnal tetap kosong dan saldo buku besar demo tidak berubah.
 */
class PettyCashTransactionDemoSeeder extends Seeder
{
    use BuildsFxTreasuryDemoData;

    private const FUND_CODE = 'KK-PST-01';

    private const SCALE = 2;

    /**
     * Kode kategori null = transaksi pengisian (akun lawan kas di bank).
     *
     * @var list<array{status: string, type: string, month: int, day: int, amount: string, category: string|null, description: string}>
     */
    private const TRANSACTIONS = [
        ['status' => PettyCashTransaction::STATUS_POSTED, 'type' => PettyCashTransaction::TYPE_OPENING, 'month' => 7, 'day' => 1, 'amount' => '4000000.00', 'category' => null, 'description' => 'Pengisian awal dana kas kecil kantor pusat'],
        ['status' => PettyCashTransaction::STATUS_POSTED, 'type' => PettyCashTransaction::TYPE_DISBURSEMENT, 'month' => 8, 'day' => 12, 'amount' => '285000.00', 'category' => 'KEBERSIH', 'description' => 'Pembelian perlengkapan pantry dan kebersihan kantor'],
        ['status' => PettyCashTransaction::STATUS_POSTED, 'type' => PettyCashTransaction::TYPE_DISBURSEMENT, 'month' => 10, 'day' => 6, 'amount' => '735000.00', 'category' => 'ATK-KNT', 'description' => 'Pembelian kertas, tinta printer, dan alat tulis kantor'],
        ['status' => PettyCashTransaction::STATUS_CANCELLED, 'type' => PettyCashTransaction::TYPE_DISBURSEMENT, 'month' => 10, 'day' => 21, 'amount' => '350000.00', 'category' => 'PENG-KRM', 'description' => 'Biaya kurir dokumen yang dibatalkan karena pengiriman diganti ekspedisi'],
        ['status' => PettyCashTransaction::STATUS_DRAFT, 'type' => PettyCashTransaction::TYPE_DISBURSEMENT, 'month' => 12, 'day' => 5, 'amount' => '185000.00', 'category' => 'PARKIR-TOL', 'description' => 'Biaya tol dan parkir kunjungan pelanggan tim operasional'],
    ];

    public function run(): void
    {
        $this->resetDocumentCounters();
        $fund = PettyCashFund::query()->where('code', self::FUND_CODE)->first();

        if ($fund === null) {
            return;
        }

        $categories = ExpenseCategory::query()->pluck('id', 'code');

        foreach (self::TRANSACTIONS as $definition) {
            $this->seedTransaction($fund, $definition, $categories->all());
        }

        $this->syncFundBalance($fund);
    }

    /**
     * @param  array{status: string, type: string, month: int, day: int, amount: string, category: string|null, description: string}  $definition
     * @param  array<string, int>  $categories
     */
    private function seedTransaction(PettyCashFund $fund, array $definition, array $categories): void
    {
        $date = $this->demoDate($definition['month'], $definition['day']);
        $status = $definition['status'];
        $isFunding = $definition['category'] === null;
        $wasPosted = $status !== PettyCashTransaction::STATUS_DRAFT;
        // Draf dibuat custodian (bukan Admin) agar Admin dapat memostingnya tanpa 403 `treasury.self_approval_forbidden`.
        $creatorId = $wasPosted ? $this->demoAdminUserId() : $this->custodianUserId($fund);

        $transaction = PettyCashTransaction::query()->updateOrCreate(
            ['transaction_number' => $this->nextDemoNumber('PCV', $date)],
            [
                'petty_cash_fund_id' => $fund->id,
                'branch_id' => $fund->branch_id,
                'company_id' => $fund->company_id,
                'type' => $definition['type'],
                'transaction_date' => $date->toDateString(),
                'expense_category_id' => $isFunding ? null : ($categories[$definition['category']] ?? null),
                'department_id' => null,
                'counterpart_account_id' => $this->demoAccountId($isFunding ? '11110' : '52000', $date->toDateString()),
                'amount' => $definition['amount'],
                'description' => $definition['description'],
                'status' => $status,
                'created_by' => $creatorId,
                'approved_by' => $wasPosted ? $this->demoApproverUserId($creatorId) : null,
                'posted_at' => $wasPosted ? $date->copy()->setTime(13, 0) : null,
            ],
        );

        $this->stampAt($transaction, $date);
    }

    private function custodianUserId(PettyCashFund $fund): ?int
    {
        $custodianUserId = $fund->custodian_employee_id !== null
            ? Employee::query()->whereKey($fund->custodian_employee_id)->value('user_id')
            : null;

        if ($custodianUserId !== null && (int) $custodianUserId !== (int) $this->demoAdminUserId()) {
            return (int) $custodianUserId;
        }

        return $this->demoNonAdminUserId();
    }

    private function syncFundBalance(PettyCashFund $fund): void
    {
        $balance = '0.00';

        $posted = PettyCashTransaction::query()
            ->where('petty_cash_fund_id', $fund->id)
            ->where('status', PettyCashTransaction::STATUS_POSTED)
            ->get(['type', 'amount']);

        foreach ($posted as $transaction) {
            $inflow = in_array($transaction->type, [PettyCashTransaction::TYPE_OPENING, PettyCashTransaction::TYPE_REPLENISHMENT], true);
            $balance = $inflow
                ? bcadd($balance, (string) $transaction->amount, self::SCALE)
                : bcsub($balance, (string) $transaction->amount, self::SCALE);
        }

        $fund->update(['current_balance' => $balance]);
    }
}
