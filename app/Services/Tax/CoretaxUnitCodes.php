<?php

namespace App\Services\Tax;

use App\Models\Unit;

/**
 * Kode satuan ukur DJP untuk berkas faktur dan retur faktur (#1948).
 *
 * Daftarnya disimpan di `mapping_config` templat sebagai data, supaya konsultan dapat menyesuaikannya
 * tanpa deployment. Satuan yang tidak dikenal ditulis sebagai Lainnya, bukan tebakan.
 */
final class CoretaxUnitCodes
{
    /** Lainnya. */
    public const OTHER = 'UM.0033';

    /**
     * Nama atau simbol satuan ERP (huruf kecil) => kode satuan ukur DJP (referensi Faktur PK v1.6.1).
     *
     * @return array<string, string>
     */
    public static function map(): array
    {
        $aliases = [
            'UM.0001' => ['metrik ton', 'ton'],
            'UM.0002' => ['wet ton', 'wmt'],
            'UM.0003' => ['kilogram', 'kg'],
            'UM.0004' => ['gram', 'gr'],
            'UM.0005' => ['karat'],
            'UM.0006' => ['kiloliter', 'kl'],
            'UM.0007' => ['liter', 'ltr'],
            'UM.0008' => ['barrel', 'bbl'],
            'UM.0009' => ['mmbtu'],
            'UM.0010' => ['ampere'],
            'UM.0011' => ['sentimeter kubik', 'cm³', 'cm3'],
            'UM.0012' => ['meter persegi', 'm²', 'm2'],
            'UM.0013' => ['meter'],
            'UM.0014' => ['inci', 'inch'],
            'UM.0015' => ['sentimeter', 'cm'],
            'UM.0016' => ['yard'],
            'UM.0017' => ['lusin'],
            'UM.0018' => ['unit'],
            'UM.0019' => ['set', 'perangkat'],
            'UM.0020' => ['lembar', 'lbr'],
            'UM.0021' => ['piece', 'buah', 'pcs'],
            'UM.0022' => ['boks', 'box', 'kotak'],
            'UM.0023' => ['tahun'],
            'UM.0024' => ['bulan'],
            'UM.0025' => ['minggu'],
            'UM.0026' => ['hari'],
            'UM.0027' => ['jam'],
            'UM.0028' => ['menit'],
            'UM.0029' => ['persen', '%'],
            'UM.0030' => ['kegiatan'],
            'UM.0031' => ['laporan'],
            'UM.0032' => ['bahan'],
            'UM.0034' => ['meter kubik', 'm³', 'm3'],
            'UM.0035' => ['sentimeter persegi', 'cm²', 'cm2'],
            'UM.0036' => ['drum'],
            'UM.0037' => ['karton'],
            'UM.0038' => ['kwh'],
            'UM.0039' => ['roll', 'rol'],
        ];

        $codes = [];

        foreach ($aliases as $code => $labels) {
            $codes += array_fill_keys($labels, $code);
        }

        return $codes;
    }

    /**
     * @param  array<string, mixed>  $config  `mapping_config` templat dengan `unit_codes` dan `default_unit_code`
     */
    public static function resolve(?Unit $unit, array $config): string
    {
        foreach ([$unit?->name, $unit?->symbol] as $label) {
            $code = $config['unit_codes'][mb_strtolower(trim((string) $label))] ?? null;

            if ($code !== null) {
                return (string) $code;
            }
        }

        return (string) $config['default_unit_code'];
    }
}
