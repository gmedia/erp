<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support ticket auto-assignment rules and SLA escalations (#2361).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('support_ticket_assignment_rules')) {
            Schema::create('support_ticket_assignment_rules', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('name', 150);
                $table->string('category', 20)->nullable();
                $table->string('priority', 20)->nullable();
                $table->foreignId('assignee_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('escalation_target_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->unsignedInteger('sort_order')->default(100);
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'is_active', 'sort_order'], 'star_company_active_sort_idx');
            });
        }

        if (! Schema::hasTable('support_ticket_escalations')) {
            Schema::create('support_ticket_escalations', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->foreignId('support_ticket_id')->constrained('support_tickets')->restrictOnDelete();
                $table->string('sla_type', 20);
                $table->string('level', 20);
                $table->string('idempotency_key', 191)->unique();
                $table->foreignId('escalated_to_user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('previous_priority', 20)->nullable();
                $table->string('new_priority', 20)->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('triggered_at');
                $table->timestamps();

                $table->index(['company_id', 'level', 'triggered_at'], 'ste_company_level_triggered_idx');
                $table->index(['support_ticket_id', 'sla_type'], 'ste_ticket_sla_idx');
            });
        }

        if (! Schema::hasColumn('support_tickets', 'escalation_level')) {
            Schema::table('support_tickets', function (Blueprint $table): void {
                $table->unsignedTinyInteger('escalation_level')->default(0);
            });
        }

        if (! Schema::hasColumn('support_tickets', 'escalated_at')) {
            Schema::table('support_tickets', function (Blueprint $table): void {
                $table->timestamp('escalated_at')->nullable();
            });
        }

        if (! Schema::hasColumn('support_tickets', 'assignment_rule_id')) {
            Schema::table('support_tickets', function (Blueprint $table): void {
                $table->foreignId('assignment_rule_id')
                    ->nullable()
                    ->constrained('support_ticket_assignment_rules')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('support_tickets')) {
            if (Schema::hasColumn('support_tickets', 'assignment_rule_id')) {
                Schema::table('support_tickets', function (Blueprint $table): void {
                    $table->dropConstrainedForeignId('assignment_rule_id');
                });
            }

            if (Schema::hasColumn('support_tickets', 'escalated_at')) {
                Schema::table('support_tickets', function (Blueprint $table): void {
                    $table->dropColumn('escalated_at');
                });
            }

            if (Schema::hasColumn('support_tickets', 'escalation_level')) {
                Schema::table('support_tickets', function (Blueprint $table): void {
                    $table->dropColumn('escalation_level');
                });
            }
        }

        Schema::dropIfExists('support_ticket_escalations');
        Schema::dropIfExists('support_ticket_assignment_rules');
    }
};
