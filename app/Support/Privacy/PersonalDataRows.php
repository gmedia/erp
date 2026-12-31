<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Models\Employment;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Baris milik satu subjek di setiap tabel {@see PersonalDataMap}, dan dokumen yang menahan penghapusannya (#2263).
 *
 * Memakai query builder, bukan model: anonimisasi tidak boleh memicu audit log, webhook, atau observer.
 */
final class PersonalDataRows
{
    /** @var list<string> */
    private const ENDED_EMPLOYMENT_STATUSES = ['terminated', 'resigned', 'inactive', 'dismissed', 'retired'];

    /**
     * Tabel yang punya kolom `company_id` tetapi isinya satu per subjek lintas perusahaan, bukan catatan per perusahaan.
     *
     * @var list<string>
     */
    private const SHARED_COMPANY_TABLES = ['employee_hr_profiles'];

    public function query(string $subjectType, int $subjectId, PersonalDataSource $source, ?int $companyId = null): Builder
    {
        $query = DB::table($source->table)->where(function (Builder $rows) use ($subjectType, $subjectId, $source, $companyId): void {
            foreach ($source->links as $link) {
                $rows->orWhere(function (Builder $row) use ($subjectType, $subjectId, $source, $companyId, $link): void {
                    $key = $source->table . '.' . $link['key'];

                    if (isset($link['via'])) {
                        [$table, $column] = $link['via'];
                        $parent = PersonalDataMap::sources($subjectType)[$table];
                        $row->whereIn($key, $this->query($subjectType, $subjectId, $parent, $companyId)->select($table . '.' . $column));
                    } else {
                        $row->where($key, $subjectId);
                    }

                    foreach ($link['where'] ?? [] as $column => $value) {
                        $row->where($source->table . '.' . $column, $value);
                    }
                });
            }
        });

        if ($companyId !== null
            && ! in_array($source->table, self::SHARED_COMPANY_TABLES, true)
            && Schema::hasColumn($source->table, 'company_id')) {
            CompanyQueryScope::applyColumn($query, $source->table . '.company_id', $companyId);
        }

        return $query;
    }

    /**
     * Dokumen terbuka atau hubungan kerja aktif milik subjek.
     *
     * @return list<array{code: string, count: int}>
     */
    public function holds(string $subjectType, int $subjectId): array
    {
        $holds = [];
        $employeeId = match ($subjectType) {
            PersonalDataMap::EMPLOYEE => $subjectId,
            PersonalDataMap::JOB_APPLICANT => DB::table('job_applicants')->where('id', $subjectId)->value('converted_employee_id'),
            default => null,
        };

        if ($employeeId !== null && ($active = $this->activeEmployments((int) $employeeId)) > 0) {
            $holds[] = ['code' => 'active_employment', 'count' => $active];
        }

        foreach (PersonalDataMap::HOLDS[$subjectType] as $hold) {
            $rows = DB::table($hold['table']);

            if (isset($hold['via'])) {
                [$through, $column] = $hold['via'];
                $rows->whereIn('id', DB::table($through)->where($hold['key'], $subjectId)->select($column));
            } else {
                $rows->where($hold['key'], $subjectId);
            }

            if (isset($hold['closed'])) {
                $rows->whereNotIn(PersonalDataMap::STATUS_COLUMNS[$hold['table']] ?? 'status', $hold['closed']);
            }

            if (isset($hold['balance'])) {
                $rows->where($hold['balance'], '>', 0);
            }

            if (($count = $rows->count()) > 0) {
                $holds[] = ['code' => $hold['code'], 'count' => $count];
            }
        }

        return $holds;
    }

    /**
     * Dihitung di semua perusahaan: data induk karyawan dipakai bersama, jadi perusahaan lain pun tidak boleh kehilangan
     * data karyawan aktifnya.
     */
    private function activeEmployments(int $employeeId): int
    {
        return Employment::query()
            ->where('employee_id', $employeeId)
            ->where('is_current', true)
            ->get(['termination_date', 'employment_status'])
            ->reject(fn (Employment $employment): bool => ($employment->termination_date !== null && ! $employment->termination_date->isFuture())
                || in_array(strtolower((string) $employment->employment_status), self::ENDED_EMPLOYMENT_STATUSES, true))
            ->count();
    }
}
