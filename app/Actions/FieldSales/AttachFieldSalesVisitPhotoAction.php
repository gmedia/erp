<?php

namespace App\Actions\FieldSales;

use App\Actions\FieldSales\Concerns\AssertsFieldSalesVisitAccess;
use App\Actions\FieldSales\Concerns\ValidatesFieldSalesCoordinates;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\ChunkedUpload;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Melampirkan foto kunjungan Field Sales lewat token chunk upload (T6C-FS-PR2, #1457).
 *
 * Token sudah divalidasi `UploadTokenRule('field_sales_visit_photo')` di FormRequest; berkas
 * dipromosikan di dalam transaksi yang sama dengan pembuatan baris `FieldSalesVisitPhoto`.
 * Metadata nama asli, MIME, dan ukuran diambil dari catatan `ChunkedUpload` (bukan payload klien).
 */
class AttachFieldSalesVisitPhotoAction
{
    use AssertsFieldSalesVisitAccess;
    use ValidatesFieldSalesCoordinates;

    public function __construct(
        private readonly PromoteChunkedUploadAction $promote,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(FieldSalesVisit $visit, string $uploadId, array $data = [], ?User $actor = null): FieldSalesVisitPhoto
    {
        $resolvedActor = $actor ?? Auth::user();
        $resolvedActor = $resolvedActor instanceof User ? $resolvedActor : null;

        if (isset($data['lat'])) {
            $this->assertLatitude($data['lat']);
        }

        if (isset($data['lng'])) {
            $this->assertLongitude($data['lng']);
        }

        return DB::transaction(function () use ($visit, $uploadId, $data, $resolvedActor): FieldSalesVisitPhoto {
            /** @var FieldSalesVisit $locked */
            $locked = FieldSalesVisit::query()->lockForUpdate()->findOrFail($visit->id);

            $this->assertCanModify($locked, $resolvedActor, false);

            if ($locked->status === FieldSalesVisit::STATUS_CANCELLED) {
                throw ApiErrorException::translated(422, 'field_sales.visit_cancelled', 'field_sales.visit_cancelled');
            }

            $upload = ChunkedUpload::query()->findOrFail($uploadId);
            $path = $this->promote->execute($uploadId, 'field_sales_visit_photo');

            return FieldSalesVisitPhoto::query()->create([
                'field_sales_visit_id' => $locked->id,
                'path' => $path,
                'original_name' => $upload->original_name,
                'mime_type' => $upload->mime_type,
                'size_bytes' => $upload->total_size,
                'taken_at' => isset($data['taken_at'])
                    ? Carbon::parse((string) $data['taken_at'])
                    : Carbon::now(),
                'lat' => $data['lat'] ?? null,
                'lng' => $data['lng'] ?? null,
            ])->load('visit:id,ulid');
        });
    }
}
