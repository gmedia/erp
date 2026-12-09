<?php

namespace App\Services\Assistant\Tools;

use App\Models\Asset;
use App\Models\User;
use App\Models\VehicleUnit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Draft pengajuan peminjaman kendaraan (prefill `/vehicle-loans/request`).
 * Hanya membaca unit kendaraan aktif dalam cabang user. Tidak menulis apa pun.
 */
final class DraftVehicleLoanTool extends AbstractDraftActionTool
{
    private const PURPOSE_MAX = 1000;

    public function name(): string
    {
        return 'draft_vehicle_loan';
    }

    public function description(): string
    {
        return 'Prepare a vehicle loan request DRAFT for the user to review and submit in the form. '
            . 'Does not save anything. Finds an active vehicle within the user\'s branch by plate number or name.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'vehicle_query' => ['type' => 'string', 'description' => 'Plate number or vehicle name to find (max 100 chars).'],
                'start_date' => ['type' => 'string', 'description' => 'Loan start date, format Y-m-d.'],
                'end_date' => ['type' => 'string', 'description' => 'Loan end date, format Y-m-d.'],
                'purpose' => ['type' => 'string', 'description' => 'Purpose of the loan (max 1000 chars).'],
                'destination' => ['type' => 'string', 'description' => 'Destination noted for the user; not stored in the form.'],
                'notes' => ['type' => 'string', 'description' => 'Extra notes for the user to review.'],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['vehicle_loan.request'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->effectiveBranch($user);
        $warnings = [];

        $vehicle = $this->matchVehicle($this->cleanQuery($args['vehicle_query'] ?? null), $branchId, $user);
        $startDate = $this->sanitizeDate($args['start_date'] ?? null);
        $endDate = $this->sanitizeDate($args['end_date'] ?? null);

        if (($args['vehicle_query'] ?? null) !== null && $vehicle['status'] !== 'found') {
            $warnings[] = $vehicle['status'] === 'ambiguous'
                ? 'Kendaraan ditemukan lebih dari satu. Pilih kendaraan di formulir.'
                : 'Kendaraan tidak ditemukan di cabang Anda. Pilih kendaraan di formulir.';
        }

        if (($args['start_date'] ?? null) !== null && $startDate === null) {
            $warnings[] = 'Tanggal mulai tidak valid (format Y-m-d). Isi tanggal mulai di formulir.';
        }

        if (($args['end_date'] ?? null) !== null && $endDate === null) {
            $warnings[] = 'Tanggal selesai tidak valid (format Y-m-d). Isi tanggal selesai di formulir.';
        }

        if ($startDate !== null && $endDate !== null && $endDate <= $startDate) {
            $warnings[] = 'Tanggal selesai harus setelah tanggal mulai. Periksa kembali di formulir.';
        }

        $purpose = ToolInvocationResult::truncateUntrustedText($this->stringArg($args, 'purpose'), self::PURPOSE_MAX);

        if ($purpose === '') {
            $warnings[] = 'Tujuan peminjaman belum diisi. Lengkapi di formulir.';
        }

        $destination = ToolInvocationResult::truncateUntrustedText($this->stringArg($args, 'destination'), self::NOTES_MAX);
        $notes = ToolInvocationResult::truncateUntrustedText($this->stringArg($args, 'notes'), self::NOTES_MAX);

        $prefill = [
            'vehicle_unit_id' => $vehicle['item']['id'] ?? null,
            'start_at' => $startDate,
            'end_at' => $endDate,
            'purpose' => $purpose !== '' ? $purpose : null,
            'destination' => $destination !== '' ? $destination : null,
            'notes' => $notes !== '' ? $notes : null,
        ];

        $summaryLines = array_values(array_filter([
            $vehicle['item'] !== null ? 'Kendaraan: ' . $vehicle['item']['label'] : null,
            $startDate !== null ? 'Mulai: ' . $startDate : null,
            $endDate !== null ? 'Selesai: ' . $endDate : null,
            $purpose !== '' ? 'Tujuan: ' . $purpose : null,
            $destination !== '' ? 'Tujuan perjalanan: ' . $destination : null,
            $notes !== '' ? 'Catatan: ' . $notes : null,
        ]));

        return $this->draftResult($prefill, $summaryLines, $warnings, $args);
    }

    protected function draftType(): string
    {
        return 'vehicle_loan';
    }

    protected function targetRoute(): string
    {
        return '/vehicle-loans/request';
    }

    protected function draftTitle(): string
    {
        return 'Draf peminjaman kendaraan';
    }

    /**
     * Argumen teks opsional: non-string diperlakukan sebagai kosong (tidak melempar TypeError).
     *
     * @param  array<string, mixed>  $args
     */
    private function stringArg(array $args, string $key): ?string
    {
        return is_string($args[$key] ?? null) ? $args[$key] : null;
    }

    /**
     * Unit kendaraan aktif dalam cabang efektif, dicocokkan dengan nomor plat atau nama aset.
     *
     * @return array{status: 'found'|'missing'|'ambiguous', item: array{id: int, label: string}|null}
     */
    private function matchVehicle(?string $query, ?int $branchId, User $user): array
    {
        if ($query === null) {
            return ['status' => 'missing', 'item' => null];
        }

        // whereHas('asset') selalu aktif: Asset soft-deleted (dan cabang di luar izin) tidak ikut cocok,
        // walau $branchId null (view_all_branches).
        $base = VehicleUnit::query()
            ->select(['id', 'plate_number', 'asset_id'])
            ->with('asset:id,name')
            ->where('is_active', true)
            ->whereHas('asset', function (Builder $a) use ($branchId, $user): void {
                $a->when($branchId !== null, fn (Builder $b) => $b->where('branch_id', $branchId));
                // Batas perusahaan (#1178): aset kendaraan perusahaan lain tidak boleh cocok.
                $this->scopeToUserCompany($a, $user, 'assets.company_id');
            });

        // Kecocokan persis plat lebih dulu (seperti matchRows); LIKE hanya bila persis kosong.
        $matches = (clone $base)->where('plate_number', $query)->orderBy('id')->limit(2)->get();

        if ($matches->isEmpty()) {
            $pattern = $this->likePattern($query);
            $matches = (clone $base)
                ->where(fn (Builder $q) => $q->where('plate_number', 'like', $pattern)
                    ->orWhereHas('asset', fn (Builder $a) => $a->where('name', 'like', $pattern)))
                ->orderBy('id')
                ->limit(2)
                ->get();
        }

        if ($matches->isEmpty()) {
            return ['status' => 'missing', 'item' => null];
        }

        if ($matches->count() > 1) {
            return ['status' => 'ambiguous', 'item' => null];
        }

        /** @var VehicleUnit $unit */
        $unit = $matches->first();

        $assetName = $unit->asset instanceof Asset ? (string) $unit->asset->name : '';

        return [
            'status' => 'found',
            'item' => [
                'id' => (int) $unit->id,
                'label' => trim((string) $unit->plate_number . ' ' . $assetName),
            ],
        ];
    }
}
