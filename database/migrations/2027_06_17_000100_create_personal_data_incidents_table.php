<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Register insiden kebocoran data pribadi dengan pelacakan tenggat 72 jam (#2282).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_data_incidents')) {
            Schema::create('personal_data_incidents', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('incident_number', 64);
                $table->string('title', 200);
                $table->string('severity', 20);
                $table->string('status', 20);
                $table->dateTime('detected_at');
                $table->dateTime('deadline_at');
                $table->json('affected_data_categories');
                $table->unsignedInteger('estimated_affected_count')->nullable();
                $table->text('summary');
                $table->text('containment_actions')->nullable();
                $table->dateTime('authority_notified_at')->nullable();
                $table->dateTime('subjects_notified_at')->nullable();
                $table->string('notification_reference', 191)->nullable();
                $table->foreignId('reported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('close_approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('closed_at')->nullable();
                $table->text('closure_notes')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'incident_number'], 'pdi_company_number_unique');
                $table->index(['company_id', 'status', 'deadline_at'], 'pdi_company_status_deadline_idx');
                $table->index(['company_id', 'severity'], 'pdi_company_severity_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_data_incidents');
    }
};
