<?php

namespace App\Actions\FieldSales;

use App\Actions\FieldSales\Concerns\AssertsFieldSalesVisitAccess;
use App\Exceptions\ApiErrorException;
use App\Models\CrmActivity;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pembatalan kunjungan Field Sales (T6C-FS-PR2, #1457): hanya kunjungan `planned`/`checked_in`
 * yang bisa dibatalkan, wajib menyertakan alasan atau catatan, dan tercatat di jejak aktivitas CRM.
 */
class CancelFieldSalesVisitAction
{
    use AssertsFieldSalesVisitAccess;

    public function __construct(
        private readonly RecordFieldSalesVisitActivityAction $activities,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FieldSalesVisit $visit, array $data, ?User $actor = null): FieldSalesVisit
    {
        $actor = $this->resolveActor($actor);
        $actorId = $actor instanceof User ? $actor->id : null;

        return DB::transaction(function () use ($visit, $data, $actor, $actorId): FieldSalesVisit {
            /** @var FieldSalesVisit $locked */
            $locked = FieldSalesVisit::query()->lockForUpdate()->findOrFail($visit->id);

            $this->assertCanModify($locked, $actor, false);

            if (! in_array($locked->status, [FieldSalesVisit::STATUS_PLANNED, FieldSalesVisit::STATUS_CHECKED_IN], true)) {
                throw ApiErrorException::translated(422, 'field_sales.visit_not_cancellable', 'field_sales.visit_not_cancellable');
            }

            $reason = trim((string) ($data['reason'] ?? ''));
            $notes = trim((string) ($data['notes'] ?? ''));

            if ($reason === '' && $notes === '') {
                throw ApiErrorException::translated(422, 'field_sales.cancel_reason_required', 'field_sales.cancel_reason_required');
            }

            $finalNotes = $reason !== '' && $notes !== ''
                ? $notes . "\n" . $reason
                : ($notes !== '' ? $notes : $reason);

            $cancelledAt = Carbon::now();

            $locked->update([
                'status' => FieldSalesVisit::STATUS_CANCELLED,
                'notes' => $finalNotes,
            ]);

            $this->activities->execute(
                $locked,
                'Field sales visit cancelled',
                $finalNotes,
                CrmActivity::STATUS_CANCELLED,
                $actorId ?? $locked->sales_user_id,
                $cancelledAt,
            );

            return $locked->refresh()->load(FieldSalesVisit::RESOURCE_RELATIONS);
        });
    }

    private function resolveActor(?User $actor): ?User
    {
        $resolved = $actor ?? Auth::user();

        return $resolved instanceof User ? $resolved : null;
    }
}
