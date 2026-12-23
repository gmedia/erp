<?php

use App\Models\BpjsRateConfig;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Batas upah Jaminan Pensiun naik menjadi Rp11.086.300 sejak 1 Maret 2026 (#2011). Instalasi baru mendapatkannya dari
 * BpjsRateSeeder (#1957); migrasi ini menyamakan instalasi lama. Nilainya dibekukan di sini. Tarif BPJS berlaku untuk
 * semua perusahaan, jadi tabelnya tidak punya `company_id`.
 *
 * Hanya tarif bawaan yang belum diubah dan masih berlaku setelah 28 Februari 2026 yang diberi tanggal akhir. Bila operator
 * sudah mengubahnya, atau sudah punya tarif JP lain untuk Maret 2026 dan seterusnya, tidak ada yang disentuh. Tabel kosong
 * (instalasi baru) juga dibiarkan, karena erp:bootstrap-company hanya mengisi tabel yang masih kosong.
 *
 * Perubahan dicatat di log audit beserta tanggal akhir semula. Rollback memakai catatan itu, sehingga baris dari seeder
 * tidak ikut terhapus, dan tidak melakukan apa pun bila salah satu baris sudah diubah operator.
 */
return new class extends Migration
{
    private const LOG_NAME = 'bpjs_jp_2026_wage_cap_backfill';

    private const OLD_CAP_ENDS_ON = '2026-02-28';

    private const NEW_CAP_STARTS_ON = '2026-03-01';

    private const PENSION = [
        'program' => 'jp',
        'name' => 'Jaminan Pensiun (JP)',
        'employer_rate_percent' => '2.0000',
        'employee_rate_percent' => '1.0000',
        'employer_is_taxable_object' => false,
        'employee_is_tax_deductible' => true,
        'is_active' => true,
    ];

    private const OLD_CAP = [...self::PENSION, 'wage_cap' => '10547400.00', 'effective_from' => '2024-01-01'];

    private const NEW_CAP = [
        ...self::PENSION,
        'wage_cap' => '11086300.00',
        'effective_from' => self::NEW_CAP_STARTS_ON,
        'effective_to' => null,
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $old = DB::table('bpjs_rate_configs')
                ->where(self::OLD_CAP)
                ->where(fn (Builder $query) => $query
                    ->whereNull('effective_to')
                    ->orWhere('effective_to', '>', self::OLD_CAP_ENDS_ON))
                ->first();

            if ($old === null || $this->hasOtherRateFromMarch((int) $old->id)) {
                return;
            }

            $now = now();
            $newUlid = PublicUlidColumn::generate();

            DB::table('bpjs_rate_configs')
                ->where('id', $old->id)
                ->update(['effective_to' => self::OLD_CAP_ENDS_ON, 'updated_at' => $now]);
            DB::table('bpjs_rate_configs')
                ->insert([...self::NEW_CAP, 'ulid' => $newUlid, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('activity_log')->insert([
                'log_name' => self::LOG_NAME,
                'description' => 'updated',
                'subject_type' => BpjsRateConfig::class,
                'subject_id' => $old->id,
                'event' => 'updated',
                'attribute_changes' => json_encode([
                    'attributes' => ['effective_to' => self::OLD_CAP_ENDS_ON],
                    'old' => ['effective_to' => $old->effective_to],
                ], JSON_THROW_ON_ERROR),
                'properties' => json_encode(['new_rate_ulid' => $newUlid], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $log = DB::table('activity_log')->where('log_name', self::LOG_NAME)->orderByDesc('id')->first();

            if ($log === null) {
                return;
            }

            $changes = json_decode($log->attribute_changes, true, flags: JSON_THROW_ON_ERROR);
            $properties = json_decode($log->properties, true, flags: JSON_THROW_ON_ERROR);

            $old = DB::table('bpjs_rate_configs')
                ->where('id', $log->subject_id)
                ->where([...self::OLD_CAP, 'effective_to' => self::OLD_CAP_ENDS_ON]);
            $new = DB::table('bpjs_rate_configs')
                ->where('ulid', $properties['new_rate_ulid'])
                ->where(self::NEW_CAP);

            if ($old->doesntExist() || $new->doesntExist()) {
                return;
            }

            $new->delete();
            $old->update(['effective_to' => $changes['old']['effective_to'], 'updated_at' => now()]);
            DB::table('activity_log')->where('id', $log->id)->delete();
        });
    }

    private function hasOtherRateFromMarch(int $oldId): bool
    {
        return DB::table('bpjs_rate_configs')
            ->where('program', self::PENSION['program'])
            ->where('id', '!=', $oldId)
            ->where(fn (Builder $query) => $query
                ->where('effective_from', '>=', self::NEW_CAP_STARTS_ON)
                ->orWhereNull('effective_to')
                ->orWhere('effective_to', '>=', self::NEW_CAP_STARTS_ON))
            ->exists();
    }
};
