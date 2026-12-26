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
            . 'Does not save anything. Finds an active vehicle within the user\'s branch by plate number or name. '
            . 'Call this tool even when some details are missing; do not refuse to call just to ask clarifying questions in chat unless required arguments cannot be formed. '
            . 'Missing fields are returned as form warnings.';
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

        $vehicleQuery = $this->cleanQuery($this->stringArg($args, 'vehicle_query'));
        $vehicle = $this->matchVehicle($vehicleQuery, $branchId, $user);
        $startDate = $this->sanitizeDate($args['start_date'] ?? null);
        $endDate = $this->sanitizeDate($args['end_date'] ?? null);

        if ($vehicleQuery === null) {
            $warnings[] = 'Kendaraan belum dipilih. Pilih kendaraan di formulir.';
        } elseif ($vehicle['status'] !== 'found') {
            $warnings[] = match ($vehicle['status']) {
                'ambiguous' => 'Kendaraan ditemukan lebih dari satu. Pilih kendaraan di formulir.',
                'partial' => "Kendaraan \"{$vehicleQuery}\" tidak cocok persis; kandidat terdekat {$this->formatCandidateNames($vehicle['candidates'])}. Pilih kendaraan di formulir.",
                default => 'Kendaraan tidak ditemukan di cabang Anda. Pilih kendaraan di formulir.',
            };
        }

        if ($startDate === null) {
            $warnings[] = ($args['start_date'] ?? null) !== null
                ? 'Tanggal mulai tidak valid (format Y-m-d). Isi tanggal mulai di formulir.'
                : 'Tanggal mulai belum diisi (format Y-m-d). Isi tanggal mulai di formulir.';
        }

        if ($endDate === null) {
            $warnings[] = ($args['end_date'] ?? null) !== null
                ? 'Tanggal selesai tidak valid (format Y-m-d). Isi tanggal selesai di formulir.'
                : 'Tanggal selesai belum diisi (format Y-m-d). Isi tanggal selesai di formulir.';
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
            $vehicle['status'] === 'partial' ? 'Kendaraan belum dipilih; kandidat terdekat ' . $this->formatCandidateNames($vehicle['candidates']) : null,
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
     * Hanya plat persis tunggal yang `found`; LIKE tunggal berstatus `partial` tanpa prefill id.
     *
     * @return array{status: 'found'|'missing'|'ambiguous'|'partial', item: array{id: int, label: string}|null, candidates: list<array<string, mixed>>}
     */
    private function matchVehicle(?string $query, ?int $branchId, User $user): array
    {
        if ($query === null) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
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

        // Kecocokan persis plat lebih dulu; LIKE hanya bila persis kosong.
        $isExact = true;
        $matches = (clone $base)->where('plate_number', $query)->orderBy('id')->limit(3)->get();

        if ($matches->isEmpty()) {
            $isExact = false;
            $pattern = $this->likePattern($query);
            $matches = (clone $base)
                ->where(fn (Builder $q) => $q->where('plate_number', 'like', $pattern)
                    ->orWhereHas('asset', fn (Builder $a) => $a->where('name', 'like', $pattern)))
                ->orderBy('id')
                ->limit(3)
                ->get();
        }

        if ($matches->isEmpty()) {
            return ['status' => 'missing', 'item' => null, 'candidates' => []];
        }

        $candidates = $matches->map(function (VehicleUnit $unit): array {
            $assetName = $unit->asset instanceof Asset ? (string) $unit->asset->name : '';

            return [
                'id' => (int) $unit->id,
                'label' => trim((string) $unit->plate_number . ' ' . $assetName),
            ];
        })->all();

        if (count($candidates) > 1) {
            return ['status' => 'ambiguous', 'item' => null, 'candidates' => $candidates];
        }

        if (! $isExact) {
            return ['status' => 'partial', 'item' => null, 'candidates' => $candidates];
        }

        return ['status' => 'found', 'item' => $candidates[0], 'candidates' => []];
    }
}
