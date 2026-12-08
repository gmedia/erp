<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengakuan pendapatan proyek PSAK 72 / IFRS 15 metode cost-to-cost (T4C-PR3b, #1113).
 *
 * Satu baris per proyek per periode (unik komposit). Nilai kumulatif disimpan agar periode berikutnya
 * menghitung selisih tanpa memindai buku besar. Tabel ini tidak direferensikan tabel lain sehingga
 * `down()` aman untuk InnoDB cukup dengan `dropIfExists`. Idempoten: `up()` dua kali tidak error.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('project_revenue_recognitions')) {
            return;
        }

        Schema::create('project_revenue_recognitions', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->smallInteger('period_year');
            $table->tinyInteger('period_month');
            $table->date('recognition_date');
            $table->decimal('estimated_total_cost', 18, 2);
            $table->decimal('actual_cost_to_date', 18, 2);
            $table->decimal('completion_percentage', 7, 4);
            $table->decimal('cumulative_recognized_revenue', 18, 2);
            $table->decimal('period_recognized_revenue', 18, 2);
            $table->decimal('unbilled_revenue_delta', 18, 2);
            $table->decimal('deferred_revenue_delta', 18, 2);
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['project_id', 'period_year', 'period_month'], 'project_rev_rec_project_period_unique');
            $table->index(['company_id', 'branch_id', 'status'], 'project_rev_rec_scope_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_revenue_recognitions');
    }
};
