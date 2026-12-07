<?php

use App\Models\Company;
use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxBupot21Templates;
use Illuminate\Database\Migrations\Migration;

/**
 * Template ekspor Coretax Bukti Potong PPh 21 karyawan (T3A-PR6, #1064): bulanan XML/CSV dan 1721-A1 XML.
 *
 * Idempoten (`updateOrCreate` per `code`). Hanya kolom teknis yang ditulis; jejak persetujuan U6
 * (`consultant_*`) tidak pernah disentuh, sehingga template tetap belum disetujui sampai konsultan
 * menandatangani lewat endpoint approve-u6.
 */
return new class extends Migration
{
    public function up(): void
    {
        $companyId = Company::query()->orderBy('id')->value('id');

        foreach (CoretaxBupot21Templates::definitions() as $definition) {
            CoretaxExportTemplate::query()->updateOrCreate(
                ['code' => $definition['code']],
                [...$definition, 'company_id' => $companyId],
            );
        }
    }

    public function down(): void
    {
        CoretaxExportTemplate::query()
            ->whereIn('code', array_column(CoretaxBupot21Templates::definitions(), 'code'))
            ->doesntHave('batches')
            ->delete();
    }
};
