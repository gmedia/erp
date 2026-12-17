<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema & izin AP OCR (T8A-PR3a, #1646).
 *
 * `supplier_bill_ocr_jobs` mencatat sumber dokumen, driver, status ekstraksi,
 * payload hasil yang sudah tersanitasi, serta tautan opsional ke pemasok/tagihan
 * hasil penerapan. Seluruh FK tenant/dokumen memakai restrictOnDelete; hanya
 * `applied_supplier_bill_id` yang nullable dengan nullOnDelete karena tautan
 * penerapan bersifat opsional. Izin `supplier_bill.ocr` di-upsert idempoten di
 * bawah induk `supplier_bill` yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supplier_bill_ocr_jobs')) {
            Schema::create('supplier_bill_ocr_jobs', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->string('driver', 40);
                $table->string('source_disk', 40);
                $table->string('source_path', 500);
                $table->string('source_original_name', 255);
                $table->string('source_mime_type', 80);
                $table->char('source_sha256', 64);
                $table->string('status', 24)->default('queued');
                $table->json('extracted_payload_json')->nullable();
                $table->foreignId('matched_supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
                $table->foreignId('applied_supplier_bill_id')->nullable()->constrained('supplier_bills')->nullOnDelete();
                $table->decimal('confidence_score', 5, 4)->nullable();
                $table->string('error_code', 80)->nullable();
                $table->string('error_message', 500)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                $table->index(
                    ['company_id', 'branch_id', 'status', 'created_at'],
                    'sb_ocr_jobs_company_branch_status_created_idx',
                );
            });
        }

        $supplierBill = Permission::query()->firstOrCreate(
            ['name' => 'supplier_bill'],
            ['display_name' => 'Supplier Bill', 'parent_id' => null],
        );

        Permission::query()->updateOrCreate(
            ['name' => 'supplier_bill.ocr'],
            ['display_name' => 'Run Supplier Bill OCR', 'parent_id' => $supplierBill->id],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_ocr_jobs');

        $permission = Permission::query()->where('name', 'supplier_bill.ocr')->first();

        if ($permission !== null) {
            $parentId = $permission->parent_id;
            $permission->delete();

            if ($parentId !== null) {
                $parent = Permission::query()->whereKey($parentId)->first();

                if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
                    $parent->delete();
                }
            }
        }
    }
};
