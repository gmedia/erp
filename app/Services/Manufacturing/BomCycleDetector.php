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

    /** @var array<int, list<int>> */
    private array $parentCache = [];

    /** @var array<int, int> */
    private array $ancestorMemo = [];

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

        // Kedalaman total = rantai induk di atas produk + sub-pohon di bawahnya.
        if ($this->maxAncestorDepth($productId, $excludeHeaderId) + $deepest > self::MAX_DEPTH) {
            throw ApiErrorException::translated(422, 'manufacturing.bom_depth_exceeded', 'manufacturing.bom_depth_exceeded', ['max' => self::MAX_DEPTH]);
        }
    }

    /**
     * Rantai terpanjang ke atas: berapa tingkat produk lain yang memakai $productId sebagai komponen
     * (raw_material_id -> finished_product_id) pada versi draft/active. Siklus di sisi atas diabaikan
     * (sudah dilaporkan oleh penelusuran ke bawah) dan hasil dibatasi {@see self::MAX_DEPTH} + 1.
     */
    public function maxAncestorDepth(int $productId, ?int $excludeHeaderId = null): int
    {
        $this->excludedHeaderId = $excludeHeaderId;
        $this->parentCache = [];
        $this->ancestorMemo = [];

        return $this->ancestorHeight($productId, [$productId => true]);
    }

    /**
     * @param  array<int, true>  $path
     */
    private function ancestorHeight(int $productId, array $path): int
    {
        if (isset($this->ancestorMemo[$productId])) {
            return $this->ancestorMemo[$productId];
        }

        $height = 0;

        foreach ($this->parentsOf($productId) as $parentId) {
            if (isset($path[$parentId])) {
                continue;
            }

            $height = max($height, 1 + $this->ancestorHeight($parentId, $path + [$parentId => true]));
        }

        return $this->ancestorMemo[$productId] = min($height, self::MAX_DEPTH + 1);
    }

    /**
     * @return list<int>
     */
    private function parentsOf(int $productId): array
    {
        if (isset($this->parentCache[$productId])) {
            return $this->parentCache[$productId];
        }

        return $this->parentCache[$productId] = DB::table('bill_of_materials as lines')
            ->join('bom_versions as versions', 'versions.id', '=', 'lines.bom_version_id')
            ->join('bom_headers as headers', 'headers.id', '=', 'versions.bom_header_id')
            ->where('lines.raw_material_id', $productId)
            ->whereIn('versions.status', ['draft', 'active'])
            ->when($this->excludedHeaderId !== null, fn ($query) => $query->where('headers.id', '!=', $this->excludedHeaderId))
            ->distinct()
            ->pluck('headers.finished_product_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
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
        }

        // Tidak berhenti lebih awal agar siklus pada cabang sibling berikutnya tetap terdeteksi;
        // tinggi dibatasi supaya nilai tetap kecil.
        return $this->heightMemo[$productId] = min($height, self::MAX_DEPTH + 1);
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
