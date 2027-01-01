<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Employee;
use App\Models\PettyCashFund;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;

/**
 * Dana kas kecil awal per cabang (T3B-PR1, #1036). Idempoten: kunci (`branch_id`, `code`).
 *
 * Hanya master dana. Saldo awal (`current_balance`) TIDAK diisi di sini: saldo berasal dari
 * transaksi opening yang diposting (jurnal + saldo konsisten). Dana dilewati bila COA atau
 * cabang belum tersedia, agar seeder tidak gagal di instalasi kosong.
 */
class PettyCashSeeder extends Seeder
{
    /** @var list<array{code: string, name: string, imprest_limit: string}> */
    private const FUNDS = [
        ['code' => 'KK-PST-01', 'name' => 'Kas Kecil Kantor Pusat', 'imprest_limit' => '5000000.00'],
    ];

    public function run(): void
    {
        // COA tahun berjalan, fallback ke COA 2026 Enhanced bila belum tersedia.
        $coaVersionId = DemoCalendar::currentCoaVersionId()
            ?? CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id');

        if ($coaVersionId === null) {
            return;
        }

        $glAccountId = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', '11120')
            ->value('id');

        $branch = Branch::query()->orderBy('id')->first();

        if ($glAccountId === null || $branch === null) {
            return;
        }

        $custodianId = Employee::query()->orderBy('id')->value('id');

        foreach (self::FUNDS as $fund) {
            // Kunci composite (branch_id, code) sesuai unique per cabang (B8).
            PettyCashFund::query()->updateOrCreate(
                ['branch_id' => $branch->id, 'code' => $fund['code']],
                [
                    'name' => $fund['name'],
                    'branch_id' => $branch->id,
                    'company_id' => $branch->company_id,
                    'gl_account_id' => $glAccountId,
                    'custodian_employee_id' => $custodianId,
                    'currency' => 'IDR',
                    'imprest_limit' => $fund['imprest_limit'],
                    'is_active' => true,
                ],
            );
        }
    }
}
