<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konektor Bank Indonesia SNAP BI (T7B2-PR2, #1621): koneksi per perusahaan,
 * kesiapan tabel event webhook (PR3), dan izin `snap_bi` (+ manage/sync).
 *
 * Seluruh FK finansial/tenant memakai restrictOnDelete. Kredensial disimpan
 * terenkripsi di kolom `*_encrypted` dan tidak pernah diserialisasi model.
 */
return new class extends Migration
{
    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'snap_bi' => [
            'display_name' => 'SNAP BI Bank Connector',
            'children' => [
                'snap_bi.manage' => 'Manage SNAP BI Connections',
                'snap_bi.sync' => 'Sync SNAP BI Bank Statement',
            ],
        ],
    ];

    public function up(): void
    {
        Schema::create('snap_bi_connections', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('provider_code', 60);
            $table->string('environment', 20)->default('sandbox');
            $table->string('base_url', 500);
            $table->string('token_path', 255)->default('/openapi/v1.0/access-token/b2b');
            $table->string('balance_inquiry_path', 255)->default('/openapi/v1.0/balance-inquiry');
            $table->string('bank_statement_path', 255)->default('/openapi/v1.0/bank-statement');
            $table->string('account_no', 64);
            $table->string('partner_id', 64);
            $table->string('channel_id', 32)->default('95221');
            $table->string('client_id', 128);
            $table->text('client_secret_encrypted');
            $table->longText('private_key_pem_encrypted');
            $table->text('bank_public_key_pem')->nullable();
            $table->string('inbound_signature_mode', 24)->default('symmetric_hmac');
            $table->text('webhook_secret_encrypted')->nullable();
            $table->json('allowed_webhook_cidrs')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 32)->nullable();
            $table->string('last_sync_summary', 500)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'is_active'], 'snap_bi_connections_company_active_index');
            $table->index(['company_id', 'bank_account_id'], 'snap_bi_connections_company_account_index');
            $table->index('branch_id');
            $table->index('bank_account_id');
        });

        Schema::create('snap_bi_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('snap_bi_connection_id')->constrained('snap_bi_connections')->restrictOnDelete();
            $table->string('external_id', 36);
            $table->date('event_date_wib');
            $table->string('virtual_account_no', 64)->nullable();
            $table->string('payment_request_id', 128)->nullable();
            $table->string('signature_mode', 24);
            $table->string('status', 32);
            $table->json('payload');
            $table->string('response_code', 16)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->foreignId('payment_intent_id')->nullable()->constrained('payment_intents')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['snap_bi_connection_id', 'external_id', 'event_date_wib'],
                'snap_bi_webhook_events_external_unique',
            );
            $table->unique(
                ['snap_bi_connection_id', 'virtual_account_no', 'payment_request_id'],
                'snap_bi_webhook_events_va_request_unique',
            );
            $table->index('company_id');
            $table->index('payment_intent_id');
        });

        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('snap_bi_webhook_events');
        Schema::dropIfExists('snap_bi_connections');

        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};
