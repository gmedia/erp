<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'customer_invoice_items';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'tax_rule_id')) {
                $table->foreignId('tax_rule_id')
                    ->nullable()
                    ->after('tax_percent')
                    ->constrained('tax_rules')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn(self::TABLE, 'dpp_multiplier_snapshot')) {
                $table->decimal('dpp_multiplier_snapshot', 12, 8)
                    ->nullable()
                    ->after('tax_rule_id');
            }

            if (! Schema::hasColumn(self::TABLE, 'dpp_amount')) {
                $table->decimal('dpp_amount', 18, 2)
                    ->nullable()
                    ->after('dpp_multiplier_snapshot');
            }

            if (! Schema::hasColumn(self::TABLE, 'tax_amount')) {
                $table->decimal('tax_amount', 18, 2)
                    ->nullable()
                    ->after('dpp_amount');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            if (Schema::hasColumn(self::TABLE, 'tax_rule_id')) {
                $table->dropConstrainedForeignId('tax_rule_id');
            }

            $columns = array_values(array_filter(
                ['dpp_multiplier_snapshot', 'dpp_amount', 'tax_amount'],
                static fn (string $column): bool => Schema::hasColumn(self::TABLE, $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
