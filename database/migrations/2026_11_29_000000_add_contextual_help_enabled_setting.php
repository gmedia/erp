<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => 'contextual_help_enabled'],
            [
                'group' => 'general',
                'value' => '1',
                'type' => 'boolean',
            ]
        );
    }

    public function down(): void
    {
        Setting::query()->where('key', 'contextual_help_enabled')->delete();
    }
};
