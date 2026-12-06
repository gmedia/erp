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
    private const LEAD_CONVERTED_OPPORTUNITY_FK = 'crm_leads_converted_opportunity_fk';

    private const QUOTATION_CRM_OPPORTUNITY_FK = 'sales_quotations_crm_opportunity_id_foreign';

    public function up(): void
    {
        Schema::create('crm_leads', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('lead_number', 64)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 32)->default('other');
            $table->string('company_name', 255);
            $table->string('contact_name', 255);
            $table->string('email', 255)->nullable();
            $table->string('phone', 50)->nullable();
            $table->text('address')->nullable();
            $table->decimal('estimated_value', 18, 2)->default(0);
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 32)->default('new');
            $table->foreignId('converted_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->unsignedBigInteger('converted_opportunity_id')->nullable()->index();
            $table->timestamp('converted_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('crm_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('opportunity_number', 64)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('crm_lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 255);
            $table->string('stage', 64)->default('qualification');
            $table->unsignedTinyInteger('probability')->default(20);
            $table->decimal('expected_amount', 18, 2)->default(0);
            $table->string('currency', 3)->default('IDR');
            $table->date('expected_close_date')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('lost_reason', 255)->nullable();
            $table->string('status', 32)->default('open');
            $table->foreignId('sales_quotation_id')->nullable()->constrained('sales_quotations')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('crm_activities', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('subject_type', 120);
            $table->unsignedBigInteger('subject_id');
            $table->string('activity_type', 32);
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('status', 32)->default('planned');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'scheduled_at']);
        });

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->foreign('converted_opportunity_id', self::LEAD_CONVERTED_OPPORTUNITY_FK)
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
        // Urutan terbalik: lepas FK keluar dari sales_quotations, lalu FK silang crm_leads,
        // baru tabel. crm_opportunities.crm_lead_id dan crm_activities FK ikut hilang bersama tabelnya.
        Schema::table('sales_quotations', function (Blueprint $table): void {
            $table->dropForeign(self::QUOTATION_CRM_OPPORTUNITY_FK);
            $table->dropColumn('crm_opportunity_id');
        });

        Schema::table('crm_leads', function (Blueprint $table): void {
            $table->dropForeign(self::LEAD_CONVERTED_OPPORTUNITY_FK);
        });

        Schema::dropIfExists('crm_activities');
        Schema::dropIfExists('crm_opportunities');
        Schema::dropIfExists('crm_leads');
    }
};
