<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi omnichannel inbox (T6C-PR1, #1452): kanal, percakapan, dan pesan.
 *
 * - omnichannel_channels: kanal WhatsApp atau Email per perusahaan. `credentials` disimpan
 *   terenkripsi (cast `encrypted:array` di model), tidak pernah dikembalikan ke klien.
 * - omnichannel_conversations: utas percakapan dengan satu kontak, opsional terkait
 *   CRM lead, peluang, atau pelanggan.
 * - omnichannel_messages: pesan masuk/keluar. `external_message_id` unik per percakapan
 *   (bukan global) karena id pesan dari penyedia hanya unik dalam satu utas kanal.
 *
 * Aditif: tidak mengubah tabel CRM atau tabel lain yang sudah ada.
 * FK ke branch/company memakai restrictOnDelete (aturan ZeroRework: tenant FK tidak boleh nullOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('omnichannel_channels', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 255);
            $table->string('channel_type', 32);
            $table->text('credentials')->nullable();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'name'], 'omnichannel_channels_company_name_unique');
            $table->index(['company_id', 'channel_type', 'is_active'], 'omnichannel_channels_scope_index');
        });

        Schema::create('omnichannel_conversations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('omnichannel_channel_id')->constrained('omnichannel_channels')->cascadeOnDelete();
            $table->string('contact_name', 255)->nullable();
            $table->string('contact_handle', 255);
            $table->foreignId('crm_lead_id')->nullable()->constrained('crm_leads')->nullOnDelete();
            $table->foreignId('crm_opportunity_id')->nullable()->constrained('crm_opportunities')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 32)->default('open');
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->unique(['omnichannel_channel_id', 'contact_handle'], 'omnichannel_conversations_channel_contact_unique');
            $table->index(['company_id', 'branch_id', 'status'], 'omnichannel_conversations_scope_status_index');
            $table->index(['status', 'last_message_at'], 'omnichannel_conversations_status_last_message_index');
            $table->index(['assigned_user_id', 'status'], 'omnichannel_conversations_assignee_status_index');
        });

        Schema::create('omnichannel_messages', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('omnichannel_conversation_id')
                ->constrained('omnichannel_conversations')
                ->cascadeOnDelete();
            $table->string('direction', 16);
            $table->string('sender_name', 255)->nullable();
            $table->string('sender_handle', 255)->nullable();
            $table->text('body');
            $table->json('attachments')->nullable();
            $table->string('external_message_id', 255)->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('pii_redacted')->default(false);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['omnichannel_conversation_id', 'external_message_id'],
                'omnichannel_messages_conversation_external_unique',
            );
            $table->index(['omnichannel_conversation_id', 'sent_at'], 'omnichannel_messages_conversation_sent_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('omnichannel_messages');
        Schema::dropIfExists('omnichannel_conversations');
        Schema::dropIfExists('omnichannel_channels');
    }
};
