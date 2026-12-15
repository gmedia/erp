<?php

namespace App\Http\Resources\FieldSales;

use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use App\Support\FieldSales\FieldSalesCoordinateAccess;
use App\Support\FieldSales\FieldSalesUserScopeResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kunjungan Field Sales (T6C-FS-PR2, #1457). `ulid` adalah kunci URL publik; `id` tetap untuk FK.
 * Pemanggil WAJIB eager-load {@see FieldSalesVisit::RESOURCE_RELATIONS}.
 *
 * Koordinat GPS hanya diekspos kepada user yang memiliki izin `field_sales_visit`
 * (endpoint sendiri sudah dilindungi middleware permission + cakupan cabang/perusahaan).
 * Nama sales user luar cakupan perusahaan/cabang tidak diekspos.
 *
 * @property FieldSalesVisit $resource
 *
 * @mixin FieldSalesVisit
 */
class FieldSalesVisitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $visit = $this->resource;
        $canViewCoordinates = FieldSalesCoordinateAccess::canView($request);

        $data = [
            'id' => $visit->id,
            'ulid' => $visit->ulid,
            'company_id' => $visit->company_id,
            'company' => $visit->company?->only(['id', 'name']),
            'branch_id' => $visit->branch_id,
            'branch' => $visit->branch->only(['id', 'name']),
            'sales_user_id' => $visit->sales_user_id,
            'sales_user' => $this->salesUserData($visit, $request),
            'customer_id' => $visit->customer_id,
            'customer' => $visit->customer?->only(['id', 'ulid', 'name']),
            'crm_lead_id' => $visit->crm_lead_id,
            'crm_lead' => $visit->crmLead?->only(['id', 'ulid', 'lead_number']),
            'check_in_at' => $visit->check_in_at->toIso8601String(),
            'check_out_at' => $visit->check_out_at?->toIso8601String(),
            'status' => $visit->status,
            'purpose' => $visit->purpose,
            'notes' => $visit->notes,
            'consent_given_at' => $visit->consent_given_at?->toIso8601String(),
            'retention_until' => $visit->retention_until?->format('Y-m-d'),
            'photos' => $visit->photos
                ->map(fn (FieldSalesVisitPhoto $photo): array => $this->photoData($photo, $canViewCoordinates))
                ->values()
                ->all(),
            'created_at' => $visit->created_at?->toIso8601String(),
            'updated_at' => $visit->updated_at?->toIso8601String(),
        ];

        if ($canViewCoordinates) {
            $data['check_in_lat'] = $visit->check_in_lat;
            $data['check_in_lng'] = $visit->check_in_lng;
            $data['check_in_accuracy_m'] = $visit->check_in_accuracy_m;
            $data['check_out_lat'] = $visit->check_out_lat;
            $data['check_out_lng'] = $visit->check_out_lng;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function photoData(FieldSalesVisitPhoto $photo, bool $canViewCoordinates): array
    {
        $data = [
            'id' => $photo->id,
            'ulid' => $photo->ulid,
            'path' => $photo->path,
            'original_name' => $photo->original_name,
            'mime_type' => $photo->mime_type,
            'size_bytes' => $photo->size_bytes,
            'taken_at' => $photo->taken_at?->toIso8601String(),
            'created_at' => $photo->created_at?->toIso8601String(),
        ];

        if ($canViewCoordinates) {
            $data['lat'] = $photo->lat;
            $data['lng'] = $photo->lng;
        }

        return $data;
    }

    /**
     * @return array{id: int, name: string}|null
     */
    private function salesUserData(FieldSalesVisit $visit, Request $request): ?array
    {
        $salesUser = $visit->salesUser;
        $actor = $request->user();

        if ($actor instanceof User && (int) $actor->id === (int) $salesUser->id) {
            return $salesUser->only(['id', 'name']);
        }

        if (! app(FieldSalesUserScopeResolver::class)->userBelongsToVisit($salesUser, $visit)) {
            return null;
        }

        return $salesUser->only(['id', 'name']);
    }
}
