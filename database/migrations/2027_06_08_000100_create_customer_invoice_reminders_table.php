<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengingat tagihan otomatis (#2248): riwayat kirim, pengecualian per pelanggan, dan pengaturannya.
 *
 * Fitur nonaktif sampai admin menyalakannya, jadi upgrade tidak pernah mengirim email ke pelanggan dengan sendirinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_invoice_reminders')) {
            Schema::create('customer_invoice_reminders', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('customer_invoice_id')
                    ->constrained('customer_invoices', indexName: 'cust_inv_reminder_invoice_fk')
                    ->cascadeOnDelete();
                $table->date('due_date');
                $table->unsignedTinyInteger('stage');
                $table->unsignedInteger('days_overdue');
                $table->decimal('amount_due', 15, 2);
                $table->string('recipient_email');
                $table->string('status', 20);
                $table->unsignedTinyInteger('attempts')->default(1);
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                // Jatuh tempo ikut kunci: kontrabon yang menggeser tanggal memulai jenjang baru.
                $table->unique(['customer_invoice_id', 'due_date', 'stage'], 'cust_inv_reminder_stage_unique');
            });
        }

        if (! Schema::hasColumn('customers', 'payment_reminders_enabled')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->boolean('payment_reminders_enabled')->default(true)->after('credit_hold');
            });
        }

        foreach ([
            ['payment_reminder_enabled', '0', 'boolean'],
            ['payment_reminder_days', '3,14,30', 'string'],
            ['payment_reminder_locale', 'id', 'string'],
        ] as [$key, $value, $type]) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                ['group' => 'payment_reminder', 'value' => $value, 'type' => $type],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_invoice_reminders');

        if (Schema::hasColumn('customers', 'payment_reminders_enabled')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropColumn('payment_reminders_enabled');
            });
        }

        Setting::query()->where('group', 'payment_reminder')->delete();
    }
};
