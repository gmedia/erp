<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Akun Manufaktur (T4B-PR1, #1071): 51100 (Overhead Pabrik Dibebankan) dan 51200 (Selisih Biaya
 * Produksi) harus ikut section HPP (`cost_of_goods_sold`) laporan laba rugi pada DB yang sudah ada.
 *
 * Akun COA sendiri dibuat idempoten oleh CoaSeeder::ensureManufacturingAccounts(). Migrasi ini
 * hanya melakukan merge array JSON pada `report_sections.account_codes`:
 * - hanya menambah kode yang belum ada, tanpa menghapus/menimpa kustomisasi pengguna;
 * - section yang `account_codes`-nya null (memakai filter tipe) tidak diubah;
 * - sengaja TIDAK memanggil ReportConfigurationSeeder::syncForUpgrade() karena no-op pada DB existing.
 */
return new class extends Migration
{
    private const CODES = ['51100', '51200'];

    public function up(): void
    {
        foreach ($this->cogsSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $merged = array_values(array_unique([...$current, ...self::CODES]));

            if ($merged === $current) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($merged)]);
        }
    }

    public function down(): void
    {
        foreach ($this->cogsSections() as $section) {
            $current = $this->decodeCodes($section->account_codes);

            if ($current === null) {
                continue;
            }

            $remaining = array_values(array_diff($current, self::CODES));

            if ($remaining === $current) {
                continue;
            }

            DB::table('report_sections')
                ->where('id', $section->id)
                ->update(['account_codes' => json_encode($remaining)]);
        }
    }

    /**
     * @return Collection<int, object>
     */
    private function cogsSections()
    {
        return DB::table('report_sections')
            ->join('report_configurations', 'report_configurations.id', '=', 'report_sections.report_configuration_id')
            ->where('report_configurations.code', 'income_statement')
            ->where('report_sections.code', 'cost_of_goods_sold')
            ->select('report_sections.id', 'report_sections.account_codes')
            ->get();
    }

    /**
     * @return list<string>|null null bila kolom kosong atau bukan array JSON.
     */
    private function decodeCodes(mixed $raw): ?array
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        return array_values(array_map('strval', $decoded));
    }
};
