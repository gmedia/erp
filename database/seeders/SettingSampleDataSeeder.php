<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSampleDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            // General settings
            [
                'group' => 'general',
                'key' => 'company_name',
                'value' => 'PT Nusantara Sejahtera',
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'company_address',
                'value' => 'Jl. Siliwangi No.32G, Nogotirto, Kec. Gamping, '
                    . 'Kab. Sleman, Daerah Istimewa Yogyakarta, 55592',
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'company_phone',
                'value' => '+62 21 5550 1000',
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'company_email',
                'value' => 'contact@example.com',
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'company_logo_path',
                'value' => null,
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'theme_preset',
                'value' => 'neutral',
                'type' => 'string',
            ],
            [
                'group' => 'general',
                'key' => 'contextual_help_enabled',
                'value' => '1',
                'type' => 'boolean',
            ],

            // Regional settings
            [
                'group' => 'regional',
                'key' => 'currency',
                'value' => 'IDR',
                'type' => 'string',
            ],
            [
                'group' => 'regional',
                'key' => 'date_format',
                'value' => 'd/m/Y',
                'type' => 'string',
            ],
            [
                'group' => 'regional',
                'key' => 'number_format_decimal',
                'value' => ',',
                'type' => 'string',
            ],
            [
                'group' => 'regional',
                'key' => 'number_format_thousand',
                'value' => '.',
                'type' => 'string',
            ],
            [
                'group' => 'regional',
                'key' => 'number_format_hide_decimal',
                'value' => '0',
                'type' => 'boolean',
            ],
            [
                'group' => 'mobile_app',
                'key' => 'mobile_app_max_upload_mb',
                'value' => '150',
                'type' => 'integer',
            ],
        ];

        foreach ($settings as $setting) {
            Setting::updateOrCreate(
                ['key' => $setting['key']],
                $setting
            );
        }
    }
}
