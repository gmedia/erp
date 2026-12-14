<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai field kustom bertipe per record entity (T6A-PR2, #1414). Satu baris = satu definisi untuk satu
 * record. Kolom bertipe disimpan terpisah (text/number/date/boolean/json) agar query dan validasi tidak
 * bergantung pada string serialisasi. Decimal memakai DECIMAL(18,6) (BCMath di service, bukan float).
 *
 * FK ke definisi memakai RESTRICT: definisi yang masih punya nilai tidak bisa dihapus diam-diam
 * (aturan zero-rework). `entity_id` tidak punya FK karena target bisa berbeda tabel per `entity`;
 * keterikatan dijaga service (anti-IDOR lewat company_id definisi).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_field_values')) {
            return;
        }

        Schema::create('custom_field_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('custom_field_definition_id')->constrained('custom_field_definitions')->restrictOnDelete();
            $table->string('entity', 60);
            $table->unsignedBigInteger('entity_id');
            $table->text('value_text')->nullable();
            $table->decimal('value_number', 18, 6)->nullable();
            $table->date('value_date')->nullable();
            $table->boolean('value_boolean')->nullable();
            $table->json('value_json')->nullable();
            $table->timestamps();

            $table->unique(['custom_field_definition_id', 'entity', 'entity_id'], 'custom_field_values_unique_per_record');
            $table->index(['entity', 'entity_id'], 'custom_field_values_entity_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_field_values');
    }
};
