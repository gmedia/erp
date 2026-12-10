<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('business_health_checks')) {
            return;
        }

        Schema::create('business_health_checks', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->string('title', 150);
            $table->date('period_start');
            $table->date('period_end');
            $table->date('comparison_start')->nullable();
            $table->date('comparison_end')->nullable();
            $table->decimal('overall_score', 5, 2);
            $table->decimal('previous_overall_score', 5, 2)->nullable();
            $table->string('health_grade', 32);
            $table->decimal('data_completeness_pct', 5, 2);
            $table->string('narrative_source', 32);
            $table->string('llm_model_used', 128)->nullable();
            $table->json('executive_summary');
            $table->json('dimensions_payload');
            $table->json('priority_recommendations');
            $table->string('industry_benchmark_profile', 40)->default('general_trading');
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('generated_at');
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_health_checks');
    }
};
