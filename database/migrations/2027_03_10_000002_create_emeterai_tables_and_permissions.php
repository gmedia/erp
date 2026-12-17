<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mesin e-Meterai (UU Bea Meterai No. 10/2020, T7B2-PR4, #1623).
 *
 * `emeterai_configs` menyimpan konfigurasi konektor per perusahaan (default nonaktif).
 * `document_stamps` menyimpan jejak dokumen yang dimeteraikan; tautan jurnal GL multi-buku
 * berada di `document_stamp_journals` (tanpa kolom FK jurnal tunggal di `document_stamps`).
 * Seluruh FK bisnis memakai restrictOnDelete; hanya anak jurnal yang cascadeOnDelete.
 * Izin `emeterai` + anak di-upsert idempoten agar instalasi lama tanpa seeder tetap siap.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'emeterai' => [
            'display_name' => 'e-Meterai Management',
            'children' => [
                'emeterai.manage' => 'Manage e-Meterai',
                'emeterai.stamp' => 'Stamp Document with e-Meterai',
                'emeterai.void' => 'Void e-Meterai Stamp',
            ],
        ],
    ];

    public function up(): void
    {
        Schema::create('emeterai_configs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->unique()->constrained('companies')->restrictOnDelete();
            $table->string('driver', 32)->default('disabled');
            $table->string('endpoint_url', 500)->nullable();
            $table->string('client_id', 128)->nullable();
            $table->text('api_key_encrypted')->nullable();
            $table->decimal('threshold_amount_idr', 18, 4)->default('5000000.0000');
            $table->decimal('stamp_duty_amount_idr', 18, 4)->default('10000.0000');
            $table->boolean('auto_post_journal')->default(false);
            $table->foreignId('prepaid_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_active')->default(false);
            $table->timestamps();

            $table->index('prepaid_account_id');
            $table->index('expense_account_id');
        });

        Schema::create('document_stamps', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('stampable_type', 120);
            $table->unsignedBigInteger('stampable_id');
            $table->string('document_number', 80);
            $table->date('document_date');
            $table->decimal('nominal_amount_idr', 18, 4);
            $table->decimal('stamp_duty_amount_idr', 18, 4);
            $table->boolean('is_mandatory_by_threshold')->default(false);
            $table->string('status', 24)->default('draft');
            $table->string('accounting_status', 32)->default('not_applicable');
            $table->string('serial_number', 120)->nullable();
            $table->string('provider_reference', 160)->nullable();
            $table->string('idempotency_key', 80)->unique();
            $table->string('source_pdf_disk', 40);
            $table->string('source_pdf_path', 500);
            $table->char('source_pdf_sha256', 64);
            $table->string('stamped_pdf_disk', 40)->nullable();
            $table->string('stamped_pdf_path', 500)->nullable();
            $table->char('stamped_pdf_sha256', 64)->nullable();
            $table->string('response_code', 32)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->foreignId('stamped_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('stamped_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();

            $table->index(
                ['company_id', 'stampable_type', 'stampable_id'],
                'document_stamps_company_stampable_index',
            );
            $table->unique(['company_id', 'serial_number'], 'document_stamps_company_serial_unique');
            $table->index('branch_id');
            $table->index(['company_id', 'status'], 'document_stamps_company_status_index');
            $table->index('stamped_by_user_id');
        });

        Schema::create('document_stamp_journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('document_stamp_id')->constrained('document_stamps')->cascadeOnDelete();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->string('stage', 24);
            $table->string('book_code', 24)->default('STATUTORY');
            $table->timestamps();

            $table->unique(
                ['document_stamp_id', 'stage', 'book_code'],
                'document_stamp_journals_stage_book_unique',
            );
            $table->index('journal_entry_id');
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
        Schema::dropIfExists('document_stamp_journals');
        Schema::dropIfExists('document_stamps');
        Schema::dropIfExists('emeterai_configs');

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
