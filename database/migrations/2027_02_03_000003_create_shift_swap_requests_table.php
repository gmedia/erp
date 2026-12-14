<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengajuan tukar shift antar karyawan (T6D-PR5, #1395).
 *
 * Satu pengajuan per (perusahaan, pemohon, tanggal kerja). Keputusan (approve/reject) tercatat
 * `decided_by_user_id` untuk pemisahan tugas (SoD).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_swap_requests', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('requester_employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('target_employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('work_date');
            $table->foreignId('requester_shift_id')->constrained('work_shifts')->restrictOnDelete();
            $table->foreignId('target_shift_id')->nullable()->constrained('work_shifts')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->text('reason');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            // Hanya pengajuan pending yang mengunci (perusahaan, pemohon, tanggal). Status terminal
            // (rejected/cancelled) memakai NULL sehingga pemohon boleh mengajukan ulang setelah ditolak.
            // NULL dibedakan oleh MariaDB pada unique index, jadi baris terminal tidak bentrok.
            $table->unsignedBigInteger('pending_request_key')
                ->nullable()
                ->virtualAs("CASE WHEN status = 'pending' THEN requester_employee_id ELSE NULL END");

            $table->unique(['company_id', 'pending_request_key', 'work_date'], 'shift_swap_pending_requester_date_unique');
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_swap_requests');
    }
};
