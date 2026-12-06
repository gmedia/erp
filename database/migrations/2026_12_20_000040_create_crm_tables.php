<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi CRM (T2C-PR1, #994): prospek, peluang, dan aktivitas.
 *
 * - crm_leads: calon pelanggan sebelum dikonversi. converted_customer_id dan
 *   converted_opportunity_id bersifat opsional.
 * - crm_opportunities: peluang penjualan yang menjalankan pipeline `crm_opportunity_lifecycle`.
 * - crm_activities: catatan aktivitas (panggilan, rapat, email, tugas) yang menempel pada
 *   lead atau peluang lewat morph `subject`.
 * - sales_quotations.crm_opportunity_id: tautan opsional penawaran ke peluang. Penawaran
 *   standalone tetap valid dengan nilai null.
 *
 * Migrasi ini hanya skema dan aditif. Tidak men-seed document_sequences dan tidak membuat
 * tabel state-machine kustom; state dikelola lewat tabel pipeline yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('lead_name', 150);
            $table->string('company_name', 150)->nullable();
            $table->string('contact_name', 150)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('source', 32)->default('other');
            $table->string('status', 32)->default('new');
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('converted_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->unsignedBigInteger('converted_opportunity_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status'], 'crm_leads_branch_status_idx');
            $table->index(['owner_id', 'status'], 'crm_leads_owner_status_idx');
        });

        Schema::create('crm_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('opportunity_name', 150);
            $table->foreignId('crm_lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stage', 32)->default('qualification');
            $table->string('status', 32)->default('open');
            $table->decimal('expected_value', 15, 2)->default(0);
            $table->unsignedTinyInteger('probability_percent')->default(0);
            $table->date('expected_close_date')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('lost_reason', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'stage'], 'crm_opportunities_branch_stage_idx');
            $table->index(['owner_id', 'status'], 'crm_opportunities_owner_status_idx');
        });

        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id');
            $table->string('type', 32)->default('task');
            $table->string('status', 32)->default('planned');
            $table->string('title', 191);
            $table->text('description')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id'], 'crm_activities_subject_idx');
            $table->index(['assignee_id', 'status'], 'crm_activities_assignee_status_idx');
        });

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->foreign('converted_opportunity_id', 'crm_leads_converted_opportunity_fk')
                ->references('id')
                ->on('crm_opportunities')
                ->nullOnDelete();
        });

        Schema::table('sales_quotations', function (Blueprint $table): void {
            $table->foreignId('crm_opportunity_id')
                ->nullable()
                ->after('department_id')
                ->constrained('crm_opportunities')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_quotations', function (Blueprint $table): void {
            $table->dropForeign(['crm_opportunity_id']);
            $table->dropColumn('crm_opportunity_id');
        });

        // Lepas FK silang lebih dulu supaya urutan drop tabel tidak terhalang constraint.
        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropForeign('crm_leads_converted_opportunity_fk');
        });

        Schema::dropIfExists('crm_activities');

        Schema::table('crm_opportunities', function (Blueprint $table): void {
            $table->dropForeign(['crm_lead_id']);
        });

        Schema::dropIfExists('crm_opportunities');
        Schema::dropIfExists('crm_leads');
    }
};
