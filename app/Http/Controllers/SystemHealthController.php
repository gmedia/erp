<?php

namespace App\Http\Controllers;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Actions\SystemHealth\GetSystemHealthMetricsAction;
use App\Actions\SystemHealth\GetSystemHealthStatusAction;
use App\Health\SystemHealthRunner;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Models\SecurityLog;
use App\Services\SystemHealth\GoLiveReadinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\BackupDestination\BackupDestination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemHealthController extends Controller
{
    use ResolvesCompanyScope;

    public function index(GetSystemHealthStatusAction $action): JsonResponse
    {
        return response()->json($action->execute());
    }

    public function metrics(GetSystemHealthMetricsAction $action): JsonResponse
    {
        return response()->json($action->execute());
    }

    public function readiness(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        return response()->json(GoLiveReadinessService::evaluate($companyId));
    }

    public function runNow(SystemHealthRunner $runner, GetSystemHealthStatusAction $action): JsonResponse
    {
        $runner->run();

        return response()->json([
            'message' => __('system_health.check_completed'),
            ...$action->execute(),
        ]);
    }

    /**
     * Daftar arsip backup dari disk `backups`. Path disk tidak pernah dikirim ke klien;
     * ID unduhan adalah hash dari path arsip dan dicocokkan ulang saat unduh.
     */
    public function backups(): JsonResponse
    {
        $archives = $this->backupDestination()
            ->backups()
            ->map(fn (Backup $backup): array => [
                'id' => $this->archiveId($backup),
                'created_at' => $backup->date()->toIso8601String(),
                'size_bytes' => (int) $backup->sizeInBytes(),
            ])
            ->values();

        $newest = $archives->first();

        return response()->json([
            'archives' => $archives,
            'summary' => [
                'count' => $archives->count(),
                'total_size_bytes' => (int) $archives->sum('size_bytes'),
                'newest_at' => $newest['created_at'] ?? null,
            ],
        ]);
    }

    /**
     * Unduh arsip berdasarkan ID dari daftar arsip. ID tidak pernah dipakai sebagai
     * path: arsip dicari di koleksi arsip yang ada sehingga path traversal mustahil.
     */
    public function downloadBackup(
        Request $request,
        string $id,
        RecordSecurityLogAction $recorder,
    ): StreamedResponse {
        $backup = $this->backupDestination()
            ->backups()
            ->first(fn (Backup $candidate): bool => hash_equals($this->archiveId($candidate), $id));

        abort_if($backup === null, 404);
        abort_unless($backup->exists(), 404);

        $filename = basename($backup->path());

        $recorder->execute(
            SecurityLog::EVENT_BACKUP_DOWNLOADED,
            userId: (int) $request->user()->id,
            metadata: [
                'archive' => $filename,
                'backup_id' => $id,
                'size_bytes' => (int) $backup->sizeInBytes(),
            ],
            request: $request,
        );

        return $backup->disk()->download($backup->path(), $filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function backupDestination(): BackupDestination
    {
        return BackupDestination::create('backups', (string) config('backup.backup.name'));
    }

    private function archiveId(Backup $backup): string
    {
        return hash('sha256', $backup->path());
    }
}
