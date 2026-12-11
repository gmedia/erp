<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat disposisi status lot karena inspeksi mutu (T6B-PR4, #1335).
 *
 * Append-only: setiap perubahan status lot (karantina/rilis/tolak) menulis satu baris.
 * `qc_inspection_id` opsional menautkan disposisi ke inspeksi yang menyebabkannya, sehingga
 * rilis otomatis hanya melepas karantina yang dibuat oleh inspeksi yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qc_lot_dispositions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('product_lot_id')->constrained('product_lots')->restrictOnDelete();
            $table->foreignId('qc_inspection_id')->nullable()->constrained('qc_inspections')->restrictOnDelete();
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->text('reason');
            $table->foreignId('disposed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('disposed_at');
            $table->timestamps();

            $table->index(['company_id', 'product_lot_id', 'disposed_at'], 'qc_lot_dispositions_history_idx');
            $table->index('qc_inspection_id', 'qc_lot_dispositions_inspection_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qc_lot_dispositions');
    }
};
