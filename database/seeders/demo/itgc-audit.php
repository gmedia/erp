<?php

use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Models\User;
use App\Services\ItgcAudit\ItgcAuditPackageGenerator;
use Illuminate\Database\Seeder;

/**
 * Paket bukti audit ITGC 5-kontrol untuk perusahaan default dan tahun fiskal terbaru.
 *
 * Seeder ini idempoten: bila paket berstatus completed untuk perusahaan dan tahun
 * fiskal tersebut sudah ada, tidak ada paket baru yang dibuat. Pada lingkungan
 * produksi seeder tidak melakukan apa pun.
 */
return new class extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($company === null) {
            return;
        }

        $fiscalYear = FiscalYear::query()
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        if ($fiscalYear === null) {
            return;
        }

        $alreadyGenerated = ItgcAuditPackage::query()
            ->where('company_id', $company->id)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', ItgcAuditPackage::STATUS_COMPLETED)
            ->exists();

        if ($alreadyGenerated) {
            return;
        }

        $generatedBy = User::query()
            ->where('email', config('app.admin'))
            ->value('id');

        app(ItgcAuditPackageGenerator::class)->generate(
            (int) $company->id,
            $fiscalYear,
            $fiscalYear->start_date->toDateString(),
            $fiscalYear->end_date->toDateString(),
            $generatedBy === null ? null : (int) $generatedBy,
        );
    }
};
