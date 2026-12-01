<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Company-scoped browser favicon settings (issue #733).
 *
 * `company_favicon_path` stores the object-storage path of the uploaded icon and
 * `company_favicon_version` is bumped on every upload/reset so the generated
 * `<link rel="icon">` URL changes and browsers refresh a cached icon.
 *
 * Idempotent: existing rows are left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => 'company_favicon_path'],
            ['group' => 'general', 'value' => '', 'type' => 'string'],
        );

        Setting::query()->firstOrCreate(
            ['key' => 'company_favicon_version'],
            ['group' => 'general', 'value' => '0', 'type' => 'string'],
        );

        cache()->forget('app.favicon');
    }

    public function down(): void
    {
        Setting::query()->whereIn('key', [
            'company_favicon_path',
            'company_favicon_version',
        ])->delete();

        cache()->forget('app.favicon');
    }
};
