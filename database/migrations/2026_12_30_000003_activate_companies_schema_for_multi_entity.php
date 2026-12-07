<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Aktivasi skema `companies` untuk multi-entitas (T4D-PR1, #1069).
 *
 * Aditif: kolom lama (`id`, `name`, timestamps) tidak berubah. `ulid` dan `code` dibuat nullable,
 * diisi (backfill), lalu diberi indeks unik. Backfill idempoten: minimal satu baris default
 * tersedia; nama perusahaan awal diambil dari setting `company_name` (fallback netral).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            if (! Schema::hasColumn('companies', 'ulid')) {
                $table->char('ulid', 26)->nullable()->after('id');
            }
            if (! Schema::hasColumn('companies', 'code')) {
                $table->string('code', 30)->nullable()->after('ulid');
            }
            if (! Schema::hasColumn('companies', 'legal_name')) {
                $table->string('legal_name', 255)->nullable();
            }
            if (! Schema::hasColumn('companies', 'tax_id')) {
                $table->string('tax_id', 50)->nullable();
            }
            if (! Schema::hasColumn('companies', 'is_pkp')) {
                $table->boolean('is_pkp')->default(false);
            }
            if (! Schema::hasColumn('companies', 'base_currency_id')) {
                $table->foreignId('base_currency_id')->nullable()->constrained('currencies')->nullOnDelete();
            }
            if (! Schema::hasColumn('companies', 'parent_company_id')) {
                $table->foreignId('parent_company_id')->nullable()->constrained('companies')->restrictOnDelete();
            }
            if (! Schema::hasColumn('companies', 'ownership_percentage')) {
                $table->decimal('ownership_percentage', 5, 2)->default('100.00');
            }
            if (! Schema::hasColumn('companies', 'consolidation_method')) {
                $table->enum('consolidation_method', ['full', 'equity', 'none'])->default('full');
            }
            if (! Schema::hasColumn('companies', 'acquisition_date')) {
                $table->date('acquisition_date')->nullable();
            }
            if (! Schema::hasColumn('companies', 'acquisition_exchange_rate')) {
                $table->decimal('acquisition_exchange_rate', 18, 6)->nullable();
            }
            if (! Schema::hasColumn('companies', 'logo_path')) {
                $table->string('logo_path', 255)->nullable();
            }
            if (! Schema::hasColumn('companies', 'is_default')) {
                $table->boolean('is_default')->default(false);
            }
            if (! Schema::hasColumn('companies', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });

        $this->backfill();

        Schema::table('companies', function (Blueprint $table): void {
            if (! $this->hasUniqueIndex('companies_ulid_unique')) {
                $table->unique('ulid');
            }
            if (! $this->hasUniqueIndex('companies_code_unique')) {
                $table->unique('code');
            }
        });
    }

    public function down(): void
    {
        // Aman di SQLite & MariaDB: self-FK (parent_company_id) dan FK keluar dilepas tanpa terblokir.
        Schema::disableForeignKeyConstraints();

        try {
            Schema::table('companies', function (Blueprint $table): void {
                if ($this->hasUniqueIndex('companies_ulid_unique')) {
                    $table->dropUnique('companies_ulid_unique');
                }
                if ($this->hasUniqueIndex('companies_code_unique')) {
                    $table->dropUnique('companies_code_unique');
                }
                if (Schema::hasColumn('companies', 'base_currency_id')) {
                    $table->dropConstrainedForeignId('base_currency_id');
                }
                if (Schema::hasColumn('companies', 'parent_company_id')) {
                    $table->dropConstrainedForeignId('parent_company_id');
                }
            });

            Schema::table('companies', function (Blueprint $table): void {
                $columns = array_values(array_filter([
                    'ulid', 'code', 'legal_name', 'tax_id', 'is_pkp', 'ownership_percentage',
                    'consolidation_method', 'acquisition_date', 'acquisition_exchange_rate',
                    'logo_path', 'is_default', 'is_active',
                ], fn (string $column): bool => Schema::hasColumn('companies', $column)));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function backfill(): void
    {
        DB::transaction(function (): void {
            if (! DB::table('companies')->exists()) {
                DB::table('companies')->insert([
                    'name' => $this->initialCompanyName(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $baseCurrencyId = DB::table('currencies')->where('code', 'IDR')->value('id');

            foreach (DB::table('companies')->orderBy('id')->get(['id', 'ulid', 'code', 'base_currency_id']) as $company) {
                $updates = [];

                if ($company->ulid === null || $company->ulid === '') {
                    $updates['ulid'] = strtolower((string) Str::ulid());
                }

                if ($company->code === null || $company->code === '') {
                    $updates['code'] = 'COMP-' . str_pad((string) $company->id, 3, '0', STR_PAD_LEFT);
                }

                if ($company->base_currency_id === null && $baseCurrencyId !== null) {
                    $updates['base_currency_id'] = $baseCurrencyId;
                }

                if ($updates !== []) {
                    DB::table('companies')->where('id', $company->id)->update($updates);
                }
            }

            if (! DB::table('companies')->where('is_default', true)->exists()) {
                DB::table('companies')
                    ->where('id', DB::table('companies')->min('id'))
                    ->update(['is_default' => true]);
            }
        });
    }

    /**
     * Nama perusahaan awal dari setting `company_name`; fallback netral (tanpa brand).
     */
    private function initialCompanyName(): string
    {
        $name = Schema::hasTable('settings')
            ? DB::table('settings')->where('key', 'company_name')->value('value')
            : null;

        return is_string($name) && trim($name) !== '' ? trim($name) : 'Default Company';
    }

    private function hasUniqueIndex(string $name): bool
    {
        return Schema::hasIndex('companies', $name);
    }
};
