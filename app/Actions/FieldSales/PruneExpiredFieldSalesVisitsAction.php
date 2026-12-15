<?php

namespace App\Actions\FieldSales;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\CrmActivity;
use App\Models\FieldSalesVisit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Penegakan retensi UU PDP Field Sales Visit: menghapus kunjungan yang melewati
 * `retention_until` beserta foto (baris DB + berkas di disk privat) dan aktivitas CRM-nya.
 */
class PruneExpiredFieldSalesVisitsAction
{
    /**
     * @return array{visits_deleted: int, photos_deleted: int, files_deleted: int}
     */
    public function execute(bool $dryRun = false, ?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now())->toDateString();
        $disk = Storage::disk(PromoteChunkedUploadAction::diskFor('field_sales_visit_photo'));
        $stats = [
            'visits_deleted' => 0,
            'photos_deleted' => 0,
            'files_deleted' => 0,
        ];

        FieldSalesVisit::query()
            ->whereNotNull('retention_until')
            ->whereDate('retention_until', '<', $today)
            ->with('photos:id,field_sales_visit_id,path')
            ->chunkById(100, function ($visits) use ($disk, $dryRun, &$stats): void {
                foreach ($visits as $visit) {
                    foreach ($visit->photos as $photo) {
                        $stats['photos_deleted']++;

                        if ($disk->exists($photo->path)) {
                            $stats['files_deleted']++;

                            if (! $dryRun) {
                                $disk->delete($photo->path);
                            }
                        }
                    }

                    $stats['visits_deleted']++;

                    if ($dryRun) {
                        continue;
                    }

                    DB::transaction(function () use ($visit): void {
                        CrmActivity::query()
                            ->where('subject_type', FieldSalesVisit::class)
                            ->where('subject_id', $visit->id)
                            ->delete();
                        $visit->photos()->delete();
                        $visit->delete();
                    });
                }
            }, 'id');

        return $stats;
    }
}
