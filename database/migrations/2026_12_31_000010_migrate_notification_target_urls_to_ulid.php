<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        NotificationTargetUrlUlidMigrator::migrate();
    }

    public function down(): void
    {
        // Intentionally empty. Konversi URL ke ULID tidak dibalik (fallback numerik tetap menangani URL lama).
    }
};
