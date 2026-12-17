<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visual BPA Rules (T8B-BPA1, #1636).
 *
 * `bpa_rules` menyimpan definisi aturan per perusahaan/cabang; `bpa_rule_executions`
 * mencatat eksekusi per event idempoten. Seluruh FK bisnis memakai restrictOnDelete
 * (kecuali eksekusi anak yang cascade saat aturan dihapus). Izin `bpa_rule` + anak
 * di-upsert idempoten agar instalasi lama tanpa seeder tetap siap.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'bpa_rule' => [
            'display_name' => 'BPA Rule',
            'children' => [
                'bpa_rule.create' => 'Create BPA Rule',
                'bpa_rule.edit' => 'Edit BPA Rule',
                'bpa_rule.delete' => 'Delete BPA Rule',
            ],
        ],
    ];

    public function up(): void
    {
        Schema::create('bpa_rules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('description', 500)->nullable();
            $table->string('event_name', 80)->index();
            $table->json('conditions_json');
            $table->json('actions_json');
            $table->smallInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(
                ['company_id', 'event_name', 'is_active', 'priority'],
                'bpa_rules_company_event_active_priority_index',
            );
            $table->index('branch_id');
            $table->index('created_by');
            $table->index('updated_by');
        });

        Schema::create('bpa_rule_executions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bpa_rule_id')->constrained('bpa_rules')->cascadeOnDelete();
            $table->string('event_name', 80);
            $table->string('event_idempotency_key', 191);
            $table->string('subject_type', 120)->nullable();
            $table->string('subject_ulid', 26)->nullable();
            $table->string('status', 24);
            $table->json('actions_summary_json')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['bpa_rule_id', 'event_idempotency_key'],
                'bpa_rule_executions_rule_key_unique',
            );
            $table->index(['company_id', 'event_name'], 'bpa_rule_executions_company_event_index');
            $table->index('event_idempotency_key');
            $table->index('subject_ulid');
        });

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
        Schema::dropIfExists('bpa_rule_executions');
        Schema::dropIfExists('bpa_rules');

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
