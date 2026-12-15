<?php

namespace App\Http\Resources\FieldSales;

use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Foto kunjungan Field Sales (T6C-FS-PR2, #1457). Metadata diambil dari catatan unggahan,
 * bukan dari payload klien; koordinat hanya diekspos ke user berizin `field_sales_visit`.
 *
 * @property FieldSalesVisitPhoto $resource
 *
 * @mixin FieldSalesVisitPhoto
 */
class FieldSalesVisitPhotoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $photo = $this->resource;
        $user = $request->user();
        $canViewCoordinates = $user instanceof User
            && ($user->employee?->hasPermission('field_sales_visit') ?? false);

        $data = [
            'id' => $photo->id,
            'ulid' => $photo->ulid,
            'field_sales_visit_id' => $photo->field_sales_visit_id,
            'visit' => $this->whenLoaded('visit', fn (): array => [
                'id' => $photo->visit->id,
                'ulid' => $photo->visit->ulid,
            ]),
            'path' => $photo->path,
            'original_name' => $photo->original_name,
            'mime_type' => $photo->mime_type,
            'size_bytes' => $photo->size_bytes,
            'taken_at' => $photo->taken_at?->toIso8601String(),
            'created_at' => $photo->created_at?->toIso8601String(),
            'updated_at' => $photo->updated_at?->toIso8601String(),
        ];

        if ($canViewCoordinates) {
            $data['lat'] = $photo->lat;
            $data['lng'] = $photo->lng;
        }

        return $data;
    }
}
