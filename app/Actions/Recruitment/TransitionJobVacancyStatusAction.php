<?php

namespace App\Actions\Recruitment;

use App\Exceptions\ApiErrorException;
use App\Models\JobVacancy;
use Illuminate\Support\Facades\DB;

/**
 * Memindahkan status lowongan mengikuti matriks `JobVacancy::TRANSITIONS` (T6D-PR2, #1392).
 *
 * Status hanya berubah lewat aksi ini (bukan CRUD). Transisi di luar matriks ditolak 422 terlokalisasi.
 * `opened_at` dicatat saat dibuka, `closed_at` saat ditutup atau dibatalkan. Baris dikunci agar dua
 * aksi bersamaan tidak saling menimpa.
 */
class TransitionJobVacancyStatusAction
{
    public function execute(JobVacancy $vacancy, string $targetStatus): JobVacancy
    {
        return DB::transaction(function () use ($vacancy, $targetStatus): JobVacancy {
            /** @var JobVacancy $locked */
            $locked = JobVacancy::query()->whereKey($vacancy->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canTransitionTo($targetStatus)) {
                throw ApiErrorException::translated(
                    422,
                    'recruitment.vacancy_status_invalid',
                    'recruitment.vacancy_status_invalid',
                    ['from' => $locked->status, 'to' => $targetStatus],
                );
            }

            $attributes = ['status' => $targetStatus];

            if ($targetStatus === JobVacancy::STATUS_OPEN) {
                $attributes['opened_at'] = now();
            }

            if (in_array($targetStatus, [JobVacancy::STATUS_CLOSED, JobVacancy::STATUS_CANCELLED], true)) {
                $attributes['closed_at'] = now();
            }

            $locked->forceFill($attributes)->save();

            return $locked->refresh();
        });
    }
}
