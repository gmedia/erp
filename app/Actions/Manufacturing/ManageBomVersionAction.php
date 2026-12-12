<?php

namespace App\Actions\Manufacturing;

use App\Exceptions\ApiErrorException;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\SubcontractOrder;
use App\Services\Manufacturing\BomCycleDetector;
use Illuminate\Support\Facades\DB;

/**
 * Aktivasi, klon, dan hapus BOM (T4B-PR2, #1080). Semua aksi mengunci header terlebih dulu
 * (`lockForUpdate`) sehingga invarian "satu versi aktif per header" dan penomoran versi atomik.
 */
class ManageBomVersionAction
{
    public function __construct(private readonly BomCycleDetector $cycles) {}

    /**
     * Mengaktifkan versi dan mengarsipkan versi aktif sebelumnya. Idempoten bila sudah aktif.
     */
    public function activate(BomHeader $header, BomVersion $version): BomVersion
    {
        return DB::transaction(function () use ($header, $version): BomVersion {
            BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();
            $locked = BomVersion::query()->where('bom_header_id', $header->id)->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === BomVersion::STATUS_ACTIVE) {
                return $locked->refresh();
            }

            $components = BillOfMaterial::query()->where('bom_version_id', $locked->id)->pluck('raw_material_id')->map(fn ($id): int => (int) $id)->all();

            if ($components === []) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_version_empty', 'manufacturing.bom_version_empty');
            }

            $this->cycles->assertValid((int) $header->finished_product_id, $components, $header->id);

            BomVersion::query()
                ->where('bom_header_id', $header->id)
                ->where('status', BomVersion::STATUS_ACTIVE)
                ->update(['status' => BomVersion::STATUS_ARCHIVED, 'updated_by' => auth()->id()]);

            $locked->update(['status' => BomVersion::STATUS_ACTIVE, 'updated_by' => auth()->id()]);

            return $locked->refresh();
        });
    }

    /**
     * Mengarsipkan versi (mis. versi aktif sebelum BOM dihapus). Idempoten bila sudah diarsipkan.
     */
    public function archive(BomHeader $header, BomVersion $version): BomVersion
    {
        return DB::transaction(function () use ($header, $version): BomVersion {
            BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();
            $locked = BomVersion::query()->where('bom_header_id', $header->id)->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === BomVersion::STATUS_ARCHIVED) {
                return $locked;
            }

            $locked->update(['status' => BomVersion::STATUS_ARCHIVED, 'updated_by' => auth()->id()]);

            return $locked->refresh();
        });
    }

    /**
     * Menyalin versi (komponen, hasil, catatan, lampiran) menjadi draft dengan nomor versi berikutnya.
     */
    public function cloneVersion(BomHeader $header, BomVersion $source): BomVersion
    {
        return DB::transaction(function () use ($header, $source): BomVersion {
            BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();
            $source = BomVersion::query()->where('bom_header_id', $header->id)->whereKey($source->id)->lockForUpdate()->firstOrFail();

            $sourceLines = BillOfMaterial::query()->where('bom_version_id', $source->id)->orderBy('sequence')->orderBy('id')->get();

            // Versi lama bisa membentuk siklus/kedalaman baru terhadap BOM lain yang berubah sejak diarsipkan.
            $this->cycles->assertValid(
                (int) $header->finished_product_id,
                $sourceLines->pluck('raw_material_id')->map(fn ($id): int => (int) $id)->all(),
                $header->id,
            );

            $next = (int) BomVersion::query()->where('bom_header_id', $header->id)->max('version_number') + 1;
            $userId = auth()->id();

            $clone = BomVersion::query()->create([
                'bom_header_id' => $header->id,
                'version_number' => $next,
                'status' => BomVersion::STATUS_DRAFT,
                'standard_batch_size' => $source->standard_batch_size,
                'standard_overhead_cost' => $source->standard_overhead_cost,
                'effective_from' => null,
                'effective_to' => null,
                'notes' => $source->notes,
                'attachment_path' => $source->attachment_path,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($sourceLines as $line) {
                BillOfMaterial::query()->create([
                    'bom_version_id' => $clone->id,
                    'company_id' => $line->company_id,
                    'finished_product_id' => $line->finished_product_id,
                    'raw_material_id' => $line->raw_material_id,
                    'quantity' => $line->quantity,
                    'waste_percentage' => $line->waste_percentage,
                    'unit_id' => $line->unit_id,
                    'sequence' => $line->sequence,
                    'notes' => $line->notes,
                ]);
            }

            return $clone->refresh();
        });
    }

    /**
     * Hapus header (versi + baris ikut terhapus via cascade). Ditolak bila ada versi aktif atau produk jadi
     * sudah dipakai perintah produksi.
     */
    public function delete(BomHeader $header): void
    {
        DB::transaction(function () use ($header): void {
            $locked = BomHeader::query()->whereKey($header->id)->lockForUpdate()->firstOrFail();

            $versions = BomVersion::query()->where('bom_header_id', $locked->id)->lockForUpdate()->get();

            if ($versions->contains(fn (BomVersion $version): bool => $version->status === BomVersion::STATUS_ACTIVE)) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_active_locked', 'manufacturing.bom_active_locked');
            }

            if (DB::table('production_orders')->where('product_id', $locked->finished_product_id)->exists()) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_in_use', 'manufacturing.bom_in_use');
            }

            // FK subcontract_orders.bill_of_material_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
            $componentIds = BillOfMaterial::query()
                ->whereIn('bom_version_id', $versions->pluck('id')->all())
                ->pluck('id')
                ->all();

            if ($componentIds !== [] && SubcontractOrder::query()->whereIn('bill_of_material_id', $componentIds)->exists()) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_in_use', 'manufacturing.bom_in_use');
            }

            $locked->delete();
        });
    }
}
