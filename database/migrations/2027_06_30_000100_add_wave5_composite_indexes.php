<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks komposit untuk audit performa Wave 5 (#2320).
 *
 * Aditif dan idempoten: indeks dilewati bila nama atau daftar kolom yang sama sudah ada.
 * Rollback hanya melepas indeks bernama tersebut dan menyiapkan indeks kolom tunggal
 * pengganti agar foreign key intercompany tetap valid di MariaDB.
 */
return new class extends Migration
{
    /**
     * @var array<string, array<string, list<string>>> table => [index name => columns]
     */
    private const INDEXES = [
        'intercompany_auto_doc_links' => [
            'ic_adl_source_company_generated_idx' => ['source_company_id', 'generated_at'],
            'ic_adl_target_company_generated_idx' => ['target_company_id', 'generated_at'],
        ],
        'support_tickets' => [
            'st_company_branch_status_idx' => ['company_id', 'branch_id', 'status'],
        ],
        'personal_data_requests' => [
            'pdr_company_branch_status_due_idx' => ['company_id', 'branch_id', 'status', 'due_at'],
        ],
        'personal_data_incidents' => [
            'pdi_company_branch_status_deadline_idx' => ['company_id', 'branch_id', 'status', 'deadline_at'],
        ],
        'purchase_rfqs' => [
            'purchase_rfqs_company_branch_status_idx' => ['company_id', 'branch_id', 'status'],
        ],
        'supplier_bills' => [
            'supplier_bills_company_status_bill_date_idx' => ['company_id', 'status', 'bill_date'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name) || Schema::hasIndex($table, $columns)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($columns, $name): void {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $dropping = array_keys($indexes);

            if ($table === 'intercompany_auto_doc_links') {
                $this->ensureForeignKeyIndex($table, 'source_company_id', 'ic_adl_source_company_fk', $dropping);
                $this->ensureForeignKeyIndex($table, 'target_company_id', 'ic_adl_target_company_fk', $dropping);
            }

            foreach ($dropping as $name) {
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }

                Schema::table($table, function (Blueprint $blueprint) use ($name): void {
                    $blueprint->dropIndex($name);
                });
            }
        }
    }

    /**
     * MariaDB menolak drop indeks yang masih melayani foreign key; sediakan indeks kolom tunggal
     * sebelum indeks kompositnya dilepas.
     *
     * @param  list<string>  $dropping
     */
    private function ensureForeignKeyIndex(string $table, string $column, string $indexName, array $dropping): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (in_array($index['name'], $dropping, true)) {
                continue;
            }

            if (($index['columns'][0] ?? null) === $column) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $indexName): void {
            $blueprint->index($column, $indexName);
        });
    }
};
