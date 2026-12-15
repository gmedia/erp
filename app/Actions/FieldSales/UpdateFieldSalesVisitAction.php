<?php

namespace App\Actions\FieldSales;

use App\Actions\FieldSales\Concerns\AssertsFieldSalesVisitAccess;
use App\Models\FieldSalesVisit;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Pembaruan catatan kunjungan Field Sales tanpa perubahan status (T6C-FS-PR2, #1457).
 */
class UpdateFieldSalesVisitAction
{
    use AssertsFieldSalesVisitAccess;

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FieldSalesVisit $visit, array $data, ?User $actor = null): FieldSalesVisit
    {
        $resolvedActor = $actor ?? Auth::user();
        $resolvedActor = $resolvedActor instanceof User ? $resolvedActor : null;

        return DB::transaction(function () use ($visit, $data, $resolvedActor): FieldSalesVisit {
            /** @var FieldSalesVisit $locked */
            $locked = FieldSalesVisit::query()->lockForUpdate()->findOrFail($visit->id);

            $this->assertCanModify($locked, $resolvedActor, false);

            if (array_key_exists('notes', $data)) {
                $locked->update(['notes' => $data['notes']]);
            }

            return $locked->refresh()->load(FieldSalesVisit::RESOURCE_RELATIONS);
        });
    }
}
