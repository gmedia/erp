<?php

namespace App\Actions\Manufacturing;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Manufacturing\SaveBomRequest;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Services\Manufacturing\BomCycleDetector;
use Illuminate\Support\Facades\DB;

/**
 * Membuat (header + versi 1 draft + baris) dan memperbarui (header + versi draft) BOM (T4B-PR2, #1080).
 *
 * Seluruhnya di dalam satu transaksi: header dikunci (`lockForUpdate`), siklus/kedalaman diperiksa
 * {@see BomCycleDetector}, lalu lampiran dipromosikan lewat {@see PromoteChunkedUploadAction} agar kegagalan
 * apa pun mengembalikan token unggah.
 */
class SaveBomAction
{
    public function __construct(
        private readonly BomCycleDetector $cycles,
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @param  array<string, mixed>  $data  hasil {@see SaveBomRequest::validate}
     */
    public function create(array $data, ?int $scopedBranchId): BomHeader
    {
        return DB::transaction(function () use ($data, $scopedBranchId): BomHeader {
            $productId = (int) $data['finished_product_id'];

            // Kunci baris produk: dua POST bersamaan untuk produk yang sama tidak boleh membuat dua header.
            Product::query()->whereKey($productId)->lockForUpdate()->firstOrFail();

            if (BomHeader::query()->where('finished_product_id', $productId)->exists()) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_product_already_has_bom', 'manufacturing.bom_product_already_has_bom');
            }

            $lines = $this->lines($data);
            $this->cycles->assertValid($productId, array_column($lines, 'raw_material_id'));

            $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : $scopedBranchId;
            $userId = auth()->id();

            $header = BomHeader::query()->create([
                'company_id' => $this->companyId($branchId),
                'branch_id' => $branchId,
                'finished_product_id' => $productId,
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $version = BomVersion::query()->create([
                'bom_header_id' => $header->id,
                'version_number' => 1,
                'status' => BomVersion::STATUS_DRAFT,
                'yield_quantity' => $data['yield_quantity'] ?? '1',
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'notes' => $data['notes'] ?? null,
                'attachment_path' => $this->promoteAttachment($data),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->replaceLines($header, $version, $lines);

            // Kolom ber-default (is_active, status, yield_quantity) harus terisi pada respons 201.
            return $header->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(BomHeader $header, array $data, ?string $versionUlid): BomHeader
    {
        return DB::transaction(function () use ($header, $data, $versionUlid): BomHeader {
            $locked = BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();
            $userId = auth()->id();

            $locked->fill([
                ...array_intersect_key($data, array_flip(['code', 'name', 'description', 'branch_id', 'is_active'])),
                'updated_by' => $userId,
            ])->save();

            $versionKeys = ['yield_quantity', 'effective_from', 'effective_to', 'notes', 'attachment_upload_id', 'lines'];

            if (array_intersect_key($data, array_flip($versionKeys)) !== []) {
                $this->updateDraftVersion($locked, $data, $versionUlid, $userId);
            }

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateDraftVersion(BomHeader $header, array $data, ?string $versionUlid, ?int $userId): void
    {
        $query = BomVersion::query()->where('bom_header_id', $header->id)->lockForUpdate();
        $version = $versionUlid !== null
            ? $query->where('ulid', strtolower($versionUlid))->first()
            : $query->where('status', BomVersion::STATUS_DRAFT)->orderByDesc('version_number')->first();

        if ($version === null) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_no_draft_version', 'manufacturing.bom_no_draft_version');
        }

        if ($version->status !== BomVersion::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_version_locked', 'manufacturing.bom_version_locked');
        }

        $lines = array_key_exists('lines', $data) ? $this->lines($data) : null;

        if ($lines !== null) {
            $this->cycles->assertValid((int) $header->finished_product_id, array_column($lines, 'raw_material_id'), $header->id);
        }

        $attributes = array_intersect_key($data, array_flip(['yield_quantity', 'effective_from', 'effective_to', 'notes']));
        $attributes['updated_by'] = $userId;

        if (! empty($data['attachment_upload_id'])) {
            $attributes['attachment_path'] = $this->promoteAttachment($data);
        }

        $version->fill($attributes)->save();

        if ($lines !== null) {
            $this->replaceLines($header, $version, $lines);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{raw_material_id: int, quantity: string, waste_percentage: string, unit_id: int|null, sequence: int, notes: string|null}>
     */
    private function lines(array $data): array
    {
        $units = Product::query()
            ->whereIn('id', array_column($data['lines'], 'raw_material_id'))
            ->pluck('unit_id', 'id');

        $lines = [];

        foreach (array_values($data['lines']) as $index => $line) {
            $materialId = (int) $line['raw_material_id'];

            $lines[] = [
                'raw_material_id' => $materialId,
                'quantity' => (string) $line['quantity'],
                'waste_percentage' => (string) ($line['waste_percentage'] ?? '0'),
                'unit_id' => isset($line['unit_id']) ? (int) $line['unit_id'] : ($units[$materialId] ?? null),
                'sequence' => (int) ($line['sequence'] ?? $index),
                'notes' => $line['notes'] ?? null,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function replaceLines(BomHeader $header, BomVersion $version, array $lines): void
    {
        BillOfMaterial::query()->where('bom_version_id', $version->id)->delete();

        foreach ($lines as $line) {
            BillOfMaterial::query()->create([
                ...$line,
                'bom_version_id' => $version->id,
                'company_id' => $header->company_id,
                'finished_product_id' => $header->finished_product_id,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function promoteAttachment(array $data): ?string
    {
        $token = $data['attachment_upload_id'] ?? null;

        return is_string($token) && $token !== ''
            ? $this->promoteUpload->execute($token, 'bom_attachment')
            : null;
    }

    private function companyId(?int $branchId): ?int
    {
        $fromBranch = $branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null;

        return $fromBranch !== null ? (int) $fromBranch : Company::query()->orderBy('id')->value('id');
    }
}
