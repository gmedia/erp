<?php

namespace App\Http\Controllers\ItgcAudit;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Services\ItgcAudit\ItgcAuditPackageGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API paket bukti audit ITGC 5-kontrol (T9C-PR5, #1686).
 *
 * URL publik memakai ULID (`{itgcAuditPackage}`). Semua query dan aksi dibatasi
 * perusahaan aktif (`ResolvesCompanyScope`); record perusahaan lain ditolak
 * 403 `company.scope_forbidden`.
 */
class ItgcAuditController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);

        $query = ItgcAuditPackage::query()
            ->where('company_id', $companyId)
            ->orderByDesc('generated_at')
            ->orderByDesc('id');

        if ($request->filled('fiscal_year_id')) {
            $query->where('fiscal_year_id', $request->integer('fiscal_year_id'));
        }

        $status = $request->input('status');
        if (is_string($status) && in_array($status, ItgcAuditPackage::STATUSES, true)) {
            $query->where('status', $status);
        }

        $packages = $query->paginate($perPage);

        return response()->json([
            'data' => $packages->getCollection()
                ->map(fn (ItgcAuditPackage $package): array => $this->packagePayload($package))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $packages->currentPage(),
                'last_page' => $packages->lastPage(),
                'per_page' => $packages->perPage(),
                'total' => $packages->total(),
            ],
        ]);
    }

    public function show(ItgcAuditPackage $itgcAuditPackage): JsonResponse
    {
        return response()->json(['data' => $this->packagePayload($itgcAuditPackage)]);
    }

    public function generate(Request $request, ItgcAuditPackageGenerator $generator): JsonResponse
    {
        $validated = $request->validate([
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date'],
        ]);

        $fiscalYear = FiscalYear::query()->findOrFail((int) $validated['fiscal_year_id']);
        $periodStart = isset($validated['period_start'])
            ? Carbon::parse((string) $validated['period_start'])->toDateString()
            : $fiscalYear->start_date->toDateString();
        $periodEnd = isset($validated['period_end'])
            ? Carbon::parse((string) $validated['period_end'])->toDateString()
            : $fiscalYear->end_date->toDateString();

        $start = Carbon::parse($periodStart)->startOfDay();
        $end = Carbon::parse($periodEnd)->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'period_end' => [__('itgc_audit.period_end_before_start')],
            ]);
        }

        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages([
                'period_end' => [__('pivot_bi.date_range_exceeded')],
            ]);
        }

        $fiscalStart = $fiscalYear->start_date->copy()->startOfDay();
        $fiscalEnd = $fiscalYear->end_date->copy()->startOfDay();

        if ($start->lt($fiscalStart)) {
            throw ValidationException::withMessages([
                'period_start' => [__('consolidation.as_of_date_outside_fiscal_year')],
            ]);
        }

        if ($end->gt($fiscalEnd)) {
            throw ValidationException::withMessages([
                'period_end' => [__('consolidation.as_of_date_outside_fiscal_year')],
            ]);
        }

        $package = $generator->generate(
            $this->activeCompanyId($request),
            $fiscalYear,
            $periodStart,
            $periodEnd,
            $request->user()?->id,
        );

        return response()->json(['data' => $this->packagePayload($package)], 201);
    }

    public function download(ItgcAuditPackage $itgcAuditPackage): StreamedResponse
    {
        $disk = Storage::disk($itgcAuditPackage->archive_disk);

        if (
            $itgcAuditPackage->status !== ItgcAuditPackage::STATUS_COMPLETED
            || $itgcAuditPackage->archive_path === ''
            || ! $disk->exists($itgcAuditPackage->archive_path)
        ) {
            throw ApiErrorException::translated(
                422,
                'itgc_audit.archive_not_ready',
                'itgc_audit.archive_not_ready',
            );
        }

        return $disk->download($itgcAuditPackage->archive_path, $itgcAuditPackage->package_code . '.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(ItgcAuditPackage $itgcAuditPackage): JsonResponse
    {
        if ($itgcAuditPackage->archive_path !== '') {
            Storage::disk($itgcAuditPackage->archive_disk)->delete($itgcAuditPackage->archive_path);
        }

        return $this->destroyModel($itgcAuditPackage);
    }

    /**
     * @return array<string, mixed>
     */
    private function packagePayload(ItgcAuditPackage $package): array
    {
        return [
            'id' => $package->id,
            'ulid' => $package->ulid,
            'company_id' => $package->company_id,
            'fiscal_year_id' => $package->fiscal_year_id,
            'period_start' => $package->period_start->toDateString(),
            'period_end' => $package->period_end->toDateString(),
            'package_code' => $package->package_code,
            'status' => $package->status,
            'controls_summary_json' => $package->controls_summary_json ?? [],
            'manifest_sha256' => $package->manifest_sha256,
            'archive_size_bytes' => $package->archive_size_bytes,
            'generated_by' => $package->generated_by,
            'generated_at' => $package->generated_at->toIso8601String(),
            'created_at' => $package->created_at?->toIso8601String(),
            'updated_at' => $package->updated_at?->toIso8601String(),
        ];
    }
}
