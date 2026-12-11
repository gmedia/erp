<?php

namespace App\Actions\Manufacturing;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Manufacturing\SaveBomRequest;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomVersion;
use App\Models\Product;
use App\Services\Manufacturing\BomCycleDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    public function create(array $data, ?int $scopedBranchId, ?int $companyId = null): BomHeader
    {
        try {
            return $this->createInTransaction($data, $scopedBranchId, $companyId);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateCode();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(BomHeader $header, array $data, ?string $versionUlid): BomHeader
    {
        try {
            return $this->updateInTransaction($header, $data, $versionUlid);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateCode();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createInTransaction(array $data, ?int $scopedBranchId, ?int $companyId = null): BomHeader
    {
        return DB::transaction(function () use ($data, $scopedBranchId, $companyId): BomHeader {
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
                // T4D-PR3b (#1121): BOM tanpa cabang (bersama) mengikuti perusahaan aktif request.
                'company_id' => $branchId === null ? ($companyId ?? BomHeader::resolveCompanyId(null)) : BomHeader::resolveCompanyId($branchId),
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
                'standard_batch_size' => $data['standard_batch_size'] ?? '1',
                'standard_overhead_cost' => $data['standard_overhead_cost'] ?? '0',
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? null,
                'notes' => $data['notes'] ?? null,
                'attachment_path' => $this->promoteAttachment($data),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->replaceLines($header, $version, $lines);

            // Kolom ber-default (is_active, status, standard_batch_size) harus terisi pada respons 201.
            return $header->refresh();
        });
    }

    private function duplicateCode(): ValidationException
    {
        return ValidationException::withMessages(['code' => [__('manufacturing.bom_code_duplicate')]]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function updateInTransaction(BomHeader $header, array $data, ?string $versionUlid): BomHeader
    {
        return DB::transaction(function () use ($header, $data, $versionUlid): BomHeader {
            $locked = BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();
            $userId = auth()->id();

            $locked->fill([
                ...array_intersect_key($data, array_flip(['code', 'name', 'description', 'branch_id', 'is_active'])),
                'updated_by' => $userId,
            ]);

            // Cabang berpindah (hanya pengguna tanpa batasan cabang): perusahaan header + baris ikut disinkronkan.
            if (array_key_exists('branch_id', $data) && $locked->isDirty('branch_id')) {
                // Mengosongkan cabang (BOM bersama) mempertahankan perusahaan record; hanya cabang baru yang memindahkan.
                if ($locked->branch_id !== null) {
                    $locked->company_id = BomHeader::resolveCompanyId((int) $locked->branch_id);
                }

                BillOfMaterial::query()
                    ->whereIn('bom_version_id', BomVersion::query()->where('bom_header_id', $locked->id)->select('id'))
                    ->update(['company_id' => $locked->company_id]);
            }

            $locked->save();

            $versionKeys = ['standard_batch_size', 'standard_overhead_cost', 'effective_from', 'effective_to', 'notes', 'attachment_upload_id', 'lines'];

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

        if ($versionUlid !== null) {
            $version = $query->where('ulid', strtolower($versionUlid))->first()
                ?? throw ApiErrorException::translated(404, 'manufacturing.bom_version_not_found', 'manufacturing.bom_version_not_found');
        } else {
            $version = $query->where('status', BomVersion::STATUS_DRAFT)->orderByDesc('version_number')->first();
        }

        if ($version === null) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_no_draft_version', 'manufacturing.bom_no_draft_version');
        }

        if ($version->status !== BomVersion::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_version_locked', 'manufacturing.bom_version_locked');
        }

        $this->assertDateRange($version, $data);

        $lines = array_key_exists('lines', $data) ? $this->lines($data) : null;

        if ($lines !== null) {
            $this->cycles->assertValid((int) $header->finished_product_id, array_column($lines, 'raw_material_id'), $header->id);
        }

        $attributes = array_intersect_key($data, array_flip(['standard_batch_size', 'standard_overhead_cost', 'effective_from', 'effective_to', 'notes']));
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
     * Cek ulang rentang tanggal terhadap versi yang sudah terkunci (validasi awal memakai baca tanpa kunci).
     *
     * @param  array<string, mixed>  $data
     */
    private function assertDateRange(BomVersion $version, array $data): void
    {
        $from = array_key_exists('effective_from', $data) ? $data['effective_from'] : $version->effective_from?->toDateString();
        $to = array_key_exists('effective_to', $data) ? $data['effective_to'] : $version->effective_to?->toDateString();

        if (is_string($from) && is_string($to) && $to < $from) {
            throw ValidationException::withMessages(['effective_to' => [__('validation.manufacturing.bom_effective_range')]]);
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
        $lineIds = BillOfMaterial::query()->where('bom_version_id', $version->id)->pluck('id');

        // FK bom_routings.bill_of_material_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        // Routing hanya boleh menempel pada versi aktif, tetapi baris versi draft lama bisa saja
        // sudah dirujuk, jadi guard ini berlaku untuk versi apa pun yang sedang diganti barisnya.
        if ($lineIds->isNotEmpty() && BomRouting::query()->whereIn('bill_of_material_id', $lineIds)->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_routing_in_use', 'manufacturing.bom_routing_in_use');
        }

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
}
