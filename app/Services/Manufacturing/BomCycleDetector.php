<?php

namespace App\Services\Manufacturing;

use App\Exceptions\ApiErrorException;
use Illuminate\Support\Facades\DB;

/**
 * Deteksi siklus & kedalaman BOM multi-level (T4B-PR2, #1080) dengan DFS.
 *
 * Graf: produk jadi -> komponen (bahan baku / barang setengah jadi). Sisi diambil dari versi `draft` dan
 * `active` header lain (versi `archived` tidak ikut), digabung dengan sisi kandidat yang sedang disimpan.
 * Siklus yang ditolak: referensi diri (A -> A) dan tidak langsung (A -> B -> C -> A).
 * Kedalaman > {@see self::MAX_DEPTH} tingkat juga ditolak (422).
 */
class BomCycleDetector
{
    public const MAX_DEPTH = 10;

    /** @var array<int, list<int>> */
    private array $edgeCache = [];

    /** @var array<int, int> */
    private array $heightMemo = [];

    private ?int $excludedHeaderId = null;

    /**
     * @param  list<int>  $componentIds  komponen langsung dari $productId pada versi kandidat
     * @param  int|null  $excludeHeaderId  header yang sedang disimpan; sisinya diganti oleh kandidat
     *
     * @throws ApiErrorException 422 manufacturing.bom_cycle_detected | manufacturing.bom_depth_exceeded
     */
    public function assertValid(int $productId, array $componentIds, ?int $excludeHeaderId = null): void
    {
        $this->edgeCache = [];
        $this->heightMemo = [];
        $this->excludedHeaderId = $excludeHeaderId;

        $deepest = 0;

        foreach (array_unique($componentIds) as $componentId) {
            if ($componentId === $productId) {
                throw ApiErrorException::translated(422, 'manufacturing.bom_cycle_detected', 'manufacturing.bom_cycle_detected');
            }

            $deepest = max($deepest, 1 + $this->height($componentId, [$productId => true]));
        }

        if ($deepest > self::MAX_DEPTH) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_depth_exceeded', 'manufacturing.bom_depth_exceeded', ['max' => self::MAX_DEPTH]);
        }
    }

    /**
     * Tinggi sub-pohon di bawah $productId (0 = daun). Bertemu node yang sedang ditelusuri = siklus.
     *
     * @param  array<int, true>  $path
     */
    private function height(int $productId, array $path): int
    {
        if (isset($path[$productId])) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_cycle_detected', 'manufacturing.bom_cycle_detected');
        }

        if (isset($this->heightMemo[$productId])) {
            return $this->heightMemo[$productId];
        }

        $path[$productId] = true;
        $height = 0;

        foreach ($this->componentsOf($productId) as $childId) {
            $height = max($height, 1 + $this->height($childId, $path));

            // Hentikan lebih awal: sudah melewati batas, tak perlu menelusuri lebih dalam.
            if ($height > self::MAX_DEPTH) {
                break;
            }
        }

        return $this->heightMemo[$productId] = $height;
    }

    /**
     * @return list<int>
     */
    private function componentsOf(int $productId): array
    {
        if (isset($this->edgeCache[$productId])) {
            return $this->edgeCache[$productId];
        }

        return $this->edgeCache[$productId] = DB::table('bill_of_materials as lines')
            ->join('bom_versions as versions', 'versions.id', '=', 'lines.bom_version_id')
            ->join('bom_headers as headers', 'headers.id', '=', 'versions.bom_header_id')
            ->where('headers.finished_product_id', $productId)
            ->whereIn('versions.status', ['draft', 'active'])
            ->when($this->excludedHeaderId !== null, fn ($query) => $query->where('headers.id', '!=', $this->excludedHeaderId))
            ->distinct()
            ->pluck('lines.raw_material_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
