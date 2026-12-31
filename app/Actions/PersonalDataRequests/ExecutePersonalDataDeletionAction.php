<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\Models\PersonalDataRequest;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use App\Support\Privacy\PersonalDataAnonymiser;
use App\Support\Privacy\PersonalDataInventory;
use App\Support\Privacy\PersonalDataMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Melaksanakan penghapusan yang sudah disetujui dengan menganonimkan data subjek (#2263).
 *
 * Hanya dijalankan orang lewat tombol; tidak ada jadwal atau proses otomatis yang memanggilnya. Permintaan yang sudah
 * selesai tidak mengubah data lagi; panggilan ulang hanya mencoba kembali berkas yang belum berhasil dihapus.
 */
final class ExecutePersonalDataDeletionAction
{
    public function __construct(
        private readonly DeletionPreconditions $preconditions,
        private readonly PersonalDataInventory $inventory,
        private readonly PersonalDataAnonymiser $anonymiser,
    ) {}

    public function execute(PersonalDataRequest $request, User $actor): PersonalDataRequest
    {
        TransactionRetrier::run(function () use ($request, $actor): void {
            // Kunci dulu, baca kemudian: pembacaan biasa pertama menentukan snapshot transaksi, jadi pemeriksaan di bawah
            // melihat dokumen yang dibuat sampai kunci didapat. Dokumen baru menunggu, karena FK-nya memerlukan baris subjek.
            $locked = PersonalDataRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();

            // Berkas ada di luar database, jadi baru dihapus setelah commit.
            DB::afterCommit(fn () => $this->deletePendingFiles($locked->id));

            if ($locked->type !== PersonalDataRequest::TYPE_DELETION) {
                throw PersonalDataRequestWorkflowAction::typeMismatch();
            }

            if ($locked->status === PersonalDataRequest::STATUS_COMPLETED) {
                return;
            }

            if ($locked->status !== PersonalDataRequest::STATUS_APPROVED) {
                throw PersonalDataRequestWorkflowAction::invalidStatus($locked);
            }

            $this->lockSubject($locked);
            $this->preconditions->assertSecondPerson($locked, $locked->approved_by);
            $this->preconditions->assertExecutable($locked);

            $summary = $this->inventory->summary($locked->subject_type, $locked->subject_id, $locked->company_id);
            $files = $this->anonymiser->anonymise(
                $locked->subject_type,
                $locked->subject_id,
                $locked->isNotifiedAbout(now()) ? null : $locked->id,
                $locked->company_id,
            );

            $locked->refresh();
            $locked->fill([
                'status' => PersonalDataRequest::STATUS_COMPLETED,
                'completed_at' => now(),
                'completed_by' => $actor->id,
                'result' => $summary,
                'pending_files' => $files === [] ? null : $files,
            ]);
            $locked->forgetRequesterWhenDone();
            $locked->save();
        });

        return $request->refresh();
    }

    private function lockSubject(PersonalDataRequest $request): void
    {
        $model = new (PersonalDataMap::SUBJECTS[$request->subject_type]);

        DB::table($model->getTable())->where('id', $request->subject_id)->lockForUpdate()->value('id');

        if ($request->subject_type === PersonalDataMap::EMPLOYEE) {
            DB::table('employments')->where('employee_id', $request->subject_id)->lockForUpdate()->pluck('id');
        }
    }

    /**
     * Berkas yang gagal dihapus tetap tercatat, terlihat di layar, dan dicoba lagi saat tombolnya ditekan ulang.
     */
    private function deletePendingFiles(int $requestId): void
    {
        $request = PersonalDataRequest::query()->find($requestId);

        if ($request === null || $request->pending_files === null) {
            return;
        }

        $remaining = [];

        foreach ($request->pending_files as $file) {
            try {
                $disk = Storage::disk($file['disk']);

                if ($disk->exists($file['path']) && ! $disk->delete($file['path'])) {
                    $remaining[] = $file;
                }
            } catch (Throwable $exception) {
                report($exception);
                $remaining[] = $file;
            }
        }

        $request->update(['pending_files' => $remaining === [] ? null : $remaining]);
    }
}
