<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 *
 * `financial_anomaly_alerts` menyimpan temuan deterministik zero-LLM atas jurnal
 * STATUTORY, tagihan pemasok, item tagihan, dan pembayaran AP. Unik per
 * `(company_id, rule_code, subject_type, subject_id)` agar pemindaian berulang
 * idempoten dan tidak membuka ulang alert yang sudah selesai/diabaikan.
 * Seluruh FK tenant/pelaku memakai restrictOnDelete (zero-rework guard #1128).
 * Izin `anomaly_alert` + anak di-upsert idempoten agar instalasi lama tanpa seeder
 * tetap siap.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'anomaly_alert' => [
            'display_name' => 'Financial Anomaly Alerts',
            'children' => [
                'anomaly_alert.view' => 'View Financial Anomaly Alerts',
                'anomaly_alert.scan' => 'Scan Financial Anomalies',
                'anomaly_alert.resolve' => 'Resolve Financial Anomaly Alerts',
            ],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('financial_anomaly_alerts')) {
            Schema::create('financial_anomaly_alerts', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('book_code', 24)->default('STATUTORY');
                $table->string('rule_code', 64);
                $table->string('severity', 16);
                $table->string('status', 24)->default('open');
                $table->string('subject_type', 64);
                $table->unsignedBigInteger('subject_id');
                $table->string('subject_reference', 120)->nullable();
                $table->string('summary', 500);
                $table->json('evidence_json')->nullable();
                $table->timestamp('detected_at');
                $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->string('resolution_note', 500)->nullable();
                $table->timestamps();

                $table->unique(
                    ['company_id', 'rule_code', 'subject_type', 'subject_id'],
                    'fin_anomaly_company_rule_subject_unique',
                );
                $table->index(
                    ['company_id', 'branch_id', 'status', 'severity'],
                    'fin_anomaly_company_branch_status_sev_idx',
                );
            });
        }

        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_anomaly_alerts');

        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};
