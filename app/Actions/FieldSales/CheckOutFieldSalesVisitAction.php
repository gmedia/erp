<?php

namespace App\Actions\FieldSales;

use App\Actions\FieldSales\Concerns\AssertsFieldSalesVisitAccess;
use App\Actions\FieldSales\Concerns\ValidatesFieldSalesCoordinates;
use App\Exceptions\ApiErrorException;
use App\Models\CrmActivity;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Check-out kunjungan Field Sales (T6C-FS-PR2, #1457): hanya kunjungan berstatus
 * `checked_in` milik sales user (atau admin `view_all_branches`) yang boleh ditutup.
 * Koordinat check-out wajib valid dan jejak aktivitas CRM dicatat.
 */
class CheckOutFieldSalesVisitAction
{
    use AssertsFieldSalesVisitAccess;
    use ValidatesFieldSalesCoordinates;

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

            $this->assertCanModify($locked, $actor);

            if ($locked->status !== FieldSalesVisit::STATUS_CHECKED_IN) {
                throw ApiErrorException::translated(422, 'field_sales.visit_not_checked_in', 'field_sales.visit_not_checked_in');
            }

            $lat = $data['check_out_lat'] ?? null;
            $lng = $data['check_out_lng'] ?? null;
            $this->assertCoordinatesPair($lat, $lng);

            $checkOutAt = isset($data['check_out_at'])
                ? Carbon::parse((string) $data['check_out_at'])
                : Carbon::now();

            $locked->update([
                'check_out_at' => $checkOutAt,
                'check_out_lat' => $lat,
                'check_out_lng' => $lng,
                'status' => FieldSalesVisit::STATUS_COMPLETED,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ]);

            $this->activities->execute(
                $locked,
                'Field sales visit check-out',
                $locked->notes,
                CrmActivity::STATUS_COMPLETED,
                $actorId ?? $locked->sales_user_id,
                $checkOutAt,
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
