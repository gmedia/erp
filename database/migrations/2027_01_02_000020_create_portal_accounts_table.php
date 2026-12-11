<?php

use App\Models\Permission;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portal pelanggan/vendor (T5B-PR1, #1292). Aditif dan nonaktif secara bawaan: login portal
 * ditolak sampai admin mengaktifkan setting `portal_enabled`. Token portal ditandai
 * `personal_access_tokens.portal_account_id` agar isolasi guard tidak bergantung pada ability saja.
 *
 * Idempoten: kolom token dan baris setting dilewati bila sudah ada (instalasi yang di-upgrade).
 */
return new class extends Migration
{
    private const PERMISSION_PARENT = 'portal_accounts';

    /**
     * @var array<string, string> permission => display name
     */
    private const PERMISSIONS = [
        'portal_accounts.create' => 'Buat Akun Portal Pelanggan/Vendor',
        'portal_accounts.edit' => 'Ubah Akun Portal Pelanggan/Vendor',
        'portal_accounts.delete' => 'Hapus Akun Portal Pelanggan/Vendor',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('portal_accounts')) {
            Schema::create('portal_accounts', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->string('portal_type', 20);
                $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
                $table->string('name', 150);
                $table->string('email', 191);
                $table->string('password');
                $table->boolean('is_active')->default(false);
                $table->timestamp('last_login_at')->nullable();
                $table->string('last_login_ip', 45)->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'email']);
                $table->index(['company_id', 'portal_type', 'customer_id']);
                $table->index(['company_id', 'portal_type', 'supplier_id']);
            });
        }

        if (! Schema::hasColumn('personal_access_tokens', 'portal_account_id')) {
            Schema::table('personal_access_tokens', function (Blueprint $table): void {
                $table->unsignedBigInteger('portal_account_id')->nullable()->after('tokenable_id')->index();
                $table->foreign('portal_account_id')->references('id')->on('portal_accounts')->cascadeOnDelete();
            });
        }

        Setting::query()->firstOrCreate(
            ['key' => 'portal_enabled'],
            ['group' => 'portal', 'value' => '0', 'type' => 'boolean'],
        );

        $parent = Permission::query()->updateOrCreate(
            ['name' => self::PERMISSION_PARENT],
            ['display_name' => 'Akun Portal Pelanggan/Vendor', 'parent_id' => null],
        );

        foreach (self::PERMISSIONS as $name => $displayName) {
            Permission::query()->updateOrCreate(
                ['name' => $name],
                ['display_name' => $displayName, 'parent_id' => $parent->id],
            );
        }
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', array_keys(self::PERMISSIONS))->delete();

        $parent = Permission::query()->where('name', self::PERMISSION_PARENT)->first();

        if ($parent !== null && ! Permission::query()->where('parent_id', $parent->id)->exists()) {
            $parent->delete();
        }

        Setting::query()->where('key', 'portal_enabled')->delete();

        if (Schema::hasColumn('personal_access_tokens', 'portal_account_id')) {
            Schema::table('personal_access_tokens', function (Blueprint $table): void {
                $table->dropForeign(['portal_account_id']);
                $table->dropIndex(['portal_account_id']);
                $table->dropColumn('portal_account_id');
            });
        }

        Schema::dropIfExists('portal_accounts');
    }
};
