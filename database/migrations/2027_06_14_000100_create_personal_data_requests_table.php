<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Register permintaan data pribadi: akses, perbaikan, dan penghapusan (#2263).
 */
return new class extends Migration
{
    private const SETTING_KEY = 'personal_data_deadline_hours';

    public function up(): void
    {
        if (! Schema::hasTable('personal_data_requests')) {
            Schema::create('personal_data_requests', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                // Cabang subjek saat permintaan dicatat; menentukan siapa yang boleh membukanya.
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('request_number', 64)->unique();
                $table->string('type', 20);
                $table->string('subject_type', 20);
                $table->unsignedBigInteger('subject_id');
                $table->ulid('subject_ulid');
                $table->string('status', 20);

                $table->string('requester_relation', 20);
                $table->string('requester_name', 150)->nullable();
                $table->string('requester_contact', 191)->nullable();
                $table->text('description')->nullable();

                $table->dateTime('received_at');
                $table->dateTime('due_at');
                $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();

                $table->dateTime('verified_at')->nullable();
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('verification_note')->nullable();

                $table->dateTime('approved_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->boolean('documents_archived')->default(false);

                $table->dateTime('exported_at')->nullable();
                $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();

                $table->dateTime('completed_at')->nullable();
                $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('completion_note')->nullable();

                $table->dateTime('rejected_at')->nullable();
                $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('rejection_reason')->nullable();

                $table->dateTime('notified_at')->nullable();
                $table->foreignId('notified_by')->nullable()->constrained('users')->nullOnDelete();

                // Ringkasan penghapusan tanpa nilai lama, dan berkas yang belum berhasil dihapus dari penyimpanan.
                $table->json('result')->nullable();
                $table->json('pending_files')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status', 'due_at'], 'pdr_company_status_due_idx');
                $table->index(['subject_type', 'subject_id'], 'pdr_subject_idx');
            });
        }

        Setting::query()->firstOrCreate(
            ['key' => self::SETTING_KEY],
            ['group' => 'personal_data', 'value' => '72', 'type' => 'integer'],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_data_requests');

        Setting::query()->where('key', self::SETTING_KEY)->delete();
    }
};
