<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\BusinessHealthCheck\GenerateBusinessHealthCheckAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\BusinessHealthCheck;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Snapshot demo Business Health Check (BHC-PR7, #1227; blueprint §4.3).
 *
 * Menghasilkan riwayat kuartalan yang nyata dari data demo yang sudah terposting, sehingga
 * `previous_overall_score`, delta, dan tren tampil apa adanya di UI. Urutan sengaja dari kuartal
 * sebelumnya ke kuartal berjalan: snapshot berikutnya membaca skor snapshot sebelumnya lewat
 * `GenerateBusinessHealthCheckAction` (bukan nilai karangan).
 *
 * Idempoten: snapshot dengan (company, branch, title) yang sama dilewati saat seed ulang.
 * Judul memakai bahasa produksi tanpa penanda data contoh.
 */
class DemoBusinessHealthCheckSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($company === null) {
            return;
        }

        $generator = User::query()->where('email', config('app.admin'))->first()
            ?? User::query()->orderBy('id')->first();

        if ($generator === null) {
            return;
        }

        $branch = Branch::query()
            ->where(fn ($query) => $query
                ->where('company_id', $company->id)
                ->orWhereNull('company_id'))
            ->orderBy('id')
            ->first();

        $currentStart = Carbon::now()->startOfQuarter();
        $currentEnd = Carbon::now()->endOfQuarter();
        $previousStart = $currentStart->copy()->subMonths(3)->startOfQuarter();
        $previousEnd = $currentStart->copy()->subDay()->endOfDay();

        $specs = [
            [
                'branch_id' => null,
                'title' => sprintf(
                    'Evaluasi Kesehatan Bisnis Konsolidasi — Kuartal %d %d',
                    (int) $previousStart->quarter,
                    (int) $previousStart->year,
                ),
                'period_start' => $previousStart->toDateString(),
                'period_end' => $previousEnd->toDateString(),
                'comparison_start' => $previousStart->copy()->subMonths(3)->startOfQuarter()->toDateString(),
                'comparison_end' => $previousStart->copy()->subDay()->toDateString(),
                'industry_benchmark_profile' => BusinessHealthCheck::PROFILE_GENERAL_TRADING,
            ],
            [
                'branch_id' => null,
                'title' => sprintf(
                    'Evaluasi Kesehatan Bisnis Konsolidasi — Kuartal %d %d',
                    (int) $currentStart->quarter,
                    (int) $currentStart->year,
                ),
                'period_start' => $currentStart->toDateString(),
                'period_end' => $currentEnd->toDateString(),
                'comparison_start' => $previousStart->toDateString(),
                'comparison_end' => $previousEnd->toDateString(),
                'industry_benchmark_profile' => BusinessHealthCheck::PROFILE_GENERAL_TRADING,
            ],
        ];

        if ($branch !== null) {
            $specs[] = [
                'branch_id' => $branch->id,
                'title' => sprintf(
                    'Evaluasi Kesehatan Bisnis Cabang %s — Kuartal %d %d',
                    $branch->name,
                    (int) $currentStart->quarter,
                    (int) $currentStart->year,
                ),
                'period_start' => $currentStart->toDateString(),
                'period_end' => $currentEnd->toDateString(),
                'comparison_start' => $previousStart->toDateString(),
                'comparison_end' => $previousEnd->toDateString(),
                'industry_benchmark_profile' => BusinessHealthCheck::PROFILE_GENERAL_TRADING,
            ];
        }

        $action = app(GenerateBusinessHealthCheckAction::class);

        foreach ($specs as $spec) {
            $exists = BusinessHealthCheck::query()
                ->where('company_id', $company->id)
                ->when(
                    $spec['branch_id'] === null,
                    fn ($query) => $query->whereNull('branch_id'),
                    fn ($query) => $query->where('branch_id', $spec['branch_id']),
                )
                ->where('title', $spec['title'])
                ->exists();

            if ($exists) {
                continue;
            }

            try {
                $action->execute($company->id, $spec['branch_id'], $generator, [
                    ...$spec,
                    'locale' => 'id',
                    'enrich_with_ai' => false,
                ]);
            } catch (ApiErrorException $exception) {
                // Tahun fiskal demo bisa belum mencakup kuartal berjalan pada instalasi lama;
                // snapshot yang gagal dilewati agar seed tetap selesai tanpa data setengah jadi.
                $this->command?->warn(
                    'Business Health Check demo dilewati: ' . $exception->getMessage(),
                );
            }
        }
    }
}
