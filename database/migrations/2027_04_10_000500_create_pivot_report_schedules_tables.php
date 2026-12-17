<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal dan riwayat pengiriman Scheduled Pivot BI (T8B-BI1, #1648).
 *
 * Additive: tabel jadwal menyimpan konfigurasi laporan pivot + kanal pengiriman, tabel delivery
 * menyimpan satu baris per (jadwal, penerima) per eksekusi. FK `branch_id` nullable tetap memakai
 * restrictOnDelete() agar penghapusan cabang tidak mengubah scope jadwal secara diam-diam.
 *
 * Izin `pivot_report.schedule` dibuat idempoten di migrasi karena RoutePermissionCatalogTest
 * berjalan tanpa seeder; definisi yang sama juga tersedia di database/seeders/permissions/pivot-bi.php.
 */
return new class extends Migration
{
    private const PERMISSION_PARENT = 'pivot_report';

    private const PERMISSION_NAME = 'pivot_report.schedule';

    public function up(): void
    {
        Schema::create('pivot_report_schedules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('pivot_report_definition_id')->constrained('pivot_report_definitions')->cascadeOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('frequency', 20);
            $table->tinyInteger('run_hour_wib')->default(7);
            $table->tinyInteger('day_of_week')->nullable();
            $table->tinyInteger('day_of_month')->nullable();
            $table->string('date_window', 32);
            $table->string('export_format', 10);
            $table->json('delivery_channels');
            $table->json('recipient_user_ids');
            $table->boolean('is_active')->default(true);
            $table->timestamp('next_run_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index('next_run_at', 'pivot_report_schedules_next_run_at_index');
            $table->index(['company_id', 'is_active'], 'pivot_report_schedules_company_active_index');
        });

        Schema::create('pivot_report_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('pivot_report_schedule_id')->constrained('pivot_report_schedules')->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 32);
            $table->json('effective_branch_ids_json')->nullable();
            $table->string('storage_disk', 40)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->string('reason_code', 80)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['pivot_report_schedule_id', 'recipient_user_id'], 'pivot_report_deliveries_schedule_recipient_index');
            $table->index(['company_id', 'status'], 'pivot_report_deliveries_company_status_index');
        });

        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION_PARENT],
            ['display_name' => 'Pivot Report', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION_NAME],
            ['display_name' => 'Schedule Pivot Report', 'parent_id' => $parent->id],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('pivot_report_deliveries');
        Schema::dropIfExists('pivot_report_schedules');

        Permission::query()->where('name', self::PERMISSION_NAME)->delete();

        $parent = Permission::query()->where('name', self::PERMISSION_PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }
    }
};
