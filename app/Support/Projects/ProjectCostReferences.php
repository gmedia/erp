<?php

namespace App\Support\Projects;

use Illuminate\Support\Facades\DB;

/**
 * Cek rujukan biaya ke proyek/tugas (T4C-PR3a, #1105). Dipakai guard hapus: baris jurnal, klaim beban,
 * item tagihan pemasok, dan entri timesheet yang masih merujuk tidak boleh kehilangan atribusi proyeknya.
 */
final class ProjectCostReferences
{
    /** @var list<string> */
    private const TABLES = ['journal_entry_lines', 'expense_claim_lines', 'supplier_bill_items', 'project_timesheet_entries'];

    public static function existsForProject(int $projectId): bool
    {
        return self::exists('project_id', $projectId);
    }

    public static function existsForTask(int $taskId): bool
    {
        return self::exists('project_task_id', $taskId);
    }

    private static function exists(string $column, int $id): bool
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->where($column, $id)->exists()) {
                return true;
            }
        }

        return false;
    }
}
