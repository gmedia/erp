<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const TABLES = [
        'purchase_order_items',
        'supplier_bill_items',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'tax_rule_id')) {
                    $table->foreignId('tax_rule_id')
                        ->nullable()
                        ->after('tax_percent')
                        ->constrained('tax_rules')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn($tableName, 'dpp_multiplier_snapshot')) {
                    $table->decimal('dpp_multiplier_snapshot', 12, 8)
                        ->nullable()
                        ->after('tax_rule_id');
                }

                if (! Schema::hasColumn($tableName, 'dpp_amount')) {
                    $table->decimal('dpp_amount', 18, 2)
                        ->nullable()
                        ->after('dpp_multiplier_snapshot');
                }

                if (! Schema::hasColumn($tableName, 'tax_amount')) {
                    $table->decimal('tax_amount', 18, 2)
                        ->nullable()
                        ->after('dpp_amount');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (Schema::hasColumn($tableName, 'tax_rule_id')) {
                    $table->dropConstrainedForeignId('tax_rule_id');
                }

                $columns = array_values(array_filter(
                    ['dpp_multiplier_snapshot', 'dpp_amount', 'tax_amount'],
                    static fn (string $column): bool => Schema::hasColumn($tableName, $column),
                ));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
