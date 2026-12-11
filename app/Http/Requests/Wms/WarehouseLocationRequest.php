<?php

namespace App\Http\Requests\Wms;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Validasi CRUD hierarki lokasi gudang Zone/Rack/Bin (T5C1-PR1, #1309).
 *
 * Satu request dipakai untuk tiga resource agar aturan scope perusahaan/cabang dan hierarki
 * konsisten. Tipe resource ditentukan dari nama route (`warehouse-zones.*`, `warehouse-racks.*`,
 * `warehouse-bins.*`).
 *
 * - Record route-bound milik perusahaan lain -> 404 (anti-IDOR), dicek di authorize() sebelum
 *   aturan unik dievaluasi.
 * - Gudang/zona/rak payload yang lintas perusahaan atau lintas gudang -> 422 (bukan 403) sesuai
 *   kontrak T5C1-PR1.
 * - Gudang payload di luar cabang user -> 404 seragam (pola WMS existing).
 */
class WarehouseLocationRequest extends AuthorizedFormRequest
{
    /** @var list<string> */
    public const ZONE_TYPES = ['receiving', 'storage', 'picking', 'staging', 'quarantine', 'returns'];

    /** @var list<string> */
    public const TEMPERATURE_CLASSES = ['ambient', 'chilled', 'frozen', 'hazmat'];

    /** @var list<string> */
    public const BIN_TYPES = ['receiving', 'storage', 'pick_face', 'staging', 'quarantine'];

    public function authorize(): bool
    {
        $current = $this->currentRecord();

        if ($current instanceof Model) {
            $this->assertRecordAccessible($current);
        }

        if (! $this->isMethodSafe()) {
            $this->assertPayloadScope($current);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return $this->indexRules();
        }

        $current = $this->currentRecord();
        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');

        return match ($this->entity()) {
            'zone' => $this->zoneRules($isUpdate, $current),
            'rack' => $this->rackRules($isUpdate, $current),
            default => $this->binRules($isUpdate, $current),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function indexRules(): array
    {
        return [
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'warehouse_zone_id' => ['nullable', 'integer', 'exists:warehouse_zones,id'],
            'warehouse_rack_id' => ['nullable', 'integer', 'exists:warehouse_racks,id'],
            'zone_type' => ['nullable', Rule::in(self::ZONE_TYPES)],
            'bin_type' => ['nullable', Rule::in(self::BIN_TYPES)],
            'barcode' => ['nullable', 'string', 'max:80'],
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function zoneRules(bool $isUpdate, ?Model $current): array
    {
        $required = $isUpdate ? 'sometimes' : 'required';
        $warehouseId = $this->effectiveWarehouseId($current);

        $codeRules = [$required, 'string', 'max:40'];
        if ($warehouseId !== null) {
            $codeRules[] = Rule::unique('warehouse_zones', 'code')
                ->where(fn ($query) => $query->where('warehouse_id', $warehouseId))
                ->ignore($current?->getKey());
        }

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'code' => $codeRules,
            'name' => [$required, 'string', 'max:120'],
            'zone_type' => ['sometimes', Rule::in(self::ZONE_TYPES)],
            'temperature_class' => ['sometimes', Rule::in(self::TEMPERATURE_CLASSES)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rackRules(bool $isUpdate, ?Model $current): array
    {
        $required = $isUpdate ? 'sometimes' : 'required';
        $warehouseId = $this->effectiveWarehouseId($current);

        $codeRules = [$required, 'string', 'max:40'];
        if ($warehouseId !== null) {
            $codeRules[] = Rule::unique('warehouse_racks', 'code')
                ->where(fn ($query) => $query->where('warehouse_id', $warehouseId))
                ->ignore($current?->getKey());
        }

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'warehouse_zone_id' => [$required, 'integer', Rule::exists('warehouse_zones', 'id')],
            'code' => $codeRules,
            'name' => [$required, 'string', 'max:120'],
            'aisle' => ['nullable', 'string', 'max:30'],
            'max_weight_kg' => $this->decimalRules(14, 2),
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function binRules(bool $isUpdate, ?Model $current): array
    {
        $required = $isUpdate ? 'sometimes' : 'required';
        $warehouseId = $this->effectiveWarehouseId($current);
        $companyId = $this->activeCompanyId();

        $codeRules = [$required, 'string', 'max:60'];
        if ($warehouseId !== null) {
            $codeRules[] = Rule::unique('warehouse_bins', 'code')
                ->where(fn ($query) => $query->where('warehouse_id', $warehouseId))
                ->ignore($current?->getKey());
        }

        $barcodeRules = ['nullable', 'string', 'max:80'];
        $barcodeRules[] = Rule::unique('warehouse_bins', 'barcode')
            ->where(fn ($query) => $query->where('company_id', $companyId))
            ->ignore($current?->getKey());

        return [
            'warehouse_id' => [$required, 'integer', Rule::exists('warehouses', 'id')],
            'warehouse_zone_id' => [$required, 'integer', Rule::exists('warehouse_zones', 'id')],
            'warehouse_rack_id' => ['nullable', 'integer', Rule::exists('warehouse_racks', 'id')],
            'code' => $codeRules,
            'barcode' => $barcodeRules,
            'level' => ['nullable', 'string', 'max:20'],
            'position' => ['nullable', 'string', 'max:20'],
            'bin_type' => ['sometimes', Rule::in(self::BIN_TYPES)],
            'max_weight_kg' => $this->decimalRules(14, 2),
            'max_volume_m3' => $this->decimalRules(14, 4),
            'max_units' => $this->decimalRules(18, 4),
            'pick_sequence' => ['sometimes', 'integer', 'min:0', 'max:999999'],
            'is_pickable' => ['sometimes', 'boolean'],
            'is_putaway_allowed' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Validasi desimal non-negatif memakai presisi/skala kolom; format akhir dilakukan BCMath di controller.
     *
     * @return list<mixed>
     */
    private function decimalRules(int $precision, int $scale): array
    {
        return [
            'nullable',
            'numeric',
            function (string $attribute, mixed $value, Closure $fail) use ($precision, $scale): void {
                if ($value === null || $value === '') {
                    return;
                }

                $string = is_int($value) || is_float($value) ? (string) $value : $value;

                if (! is_string($string) || preg_match('/^\d+(\.\d+)?$/', $string) !== 1) {
                    $fail('The :attribute must be a non-negative decimal number.');

                    return;
                }

                $normalized = bcadd($string, '0', $scale);
                [$integerPart] = explode('.', $normalized, 2);

                if (strlen($integerPart) > ($precision - $scale)) {
                    $fail("The :attribute may not have more than {$precision} digits.");
                }
            },
        ];
    }

    private function entity(): string
    {
        $name = (string) $this->route()?->getName();

        return match (true) {
            str_starts_with($name, 'warehouse-zones.') => 'zone',
            str_starts_with($name, 'warehouse-racks.') => 'rack',
            default => 'bin',
        };
    }

    private function currentRecord(): ?Model
    {
        $record = match ($this->entity()) {
            'zone' => $this->route('warehouseZone'),
            'rack' => $this->route('warehouseRack'),
            default => $this->route('warehouseBin'),
        };

        return $record instanceof Model ? $record : null;
    }

    private function effectiveWarehouseId(?Model $current): ?int
    {
        $value = $this->exists('warehouse_id')
            ? $this->input('warehouse_id')
            : $current?->getAttribute('warehouse_id');

        return $this->digitInteger($value);
    }

    private function effectiveZoneId(?Model $current): ?int
    {
        if ($this->entity() === 'zone') {
            return null;
        }

        $value = $this->exists('warehouse_zone_id')
            ? $this->input('warehouse_zone_id')
            : $current?->getAttribute('warehouse_zone_id');

        return $this->digitInteger($value);
    }

    private function effectiveRackId(?Model $current): ?int
    {
        if ($this->entity() !== 'bin') {
            return null;
        }

        $value = $this->exists('warehouse_rack_id')
            ? $this->input('warehouse_rack_id')
            : $current?->getAttribute('warehouse_rack_id');

        return $this->digitInteger($value);
    }

    private function assertRecordAccessible(Model $record): void
    {
        if ((int) $record->getAttribute('company_id') !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $warehouse = Warehouse::query()->whereKey($record->getAttribute('warehouse_id'))->first(['id', 'branch_id']);

        if ($warehouse === null) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function assertPayloadScope(?Model $current): void
    {
        $warehouseId = $this->effectiveWarehouseId($current);

        if ($warehouseId === null) {
            return;
        }

        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'company_id', 'branch_id']);

        if ($warehouse === null) {
            return;
        }

        $companyId = $this->activeCompanyId();
        $warehouseCompanyId = $this->warehouseCompanyId($warehouse);

        if ($warehouseCompanyId !== null && $warehouseCompanyId !== $companyId) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'The selected warehouse belongs to another company.',
            ]);
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }

        $this->assertZoneScope($this->effectiveZoneId($current), $warehouseId, $companyId);
        $this->assertRackScope($this->effectiveRackId($current), $warehouseId, $this->effectiveZoneId($current), $companyId);
    }

    private function assertZoneScope(?int $zoneId, int $warehouseId, int $companyId): void
    {
        if ($zoneId === null) {
            return;
        }

        $zone = WarehouseZone::query()->whereKey($zoneId)->first(['id', 'company_id', 'warehouse_id']);

        if ($zone === null) {
            return;
        }

        if ((int) $zone->warehouse_id !== $warehouseId) {
            throw ValidationException::withMessages([
                'warehouse_zone_id' => 'The selected zone does not belong to the selected warehouse.',
            ]);
        }

        if ((int) $zone->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'warehouse_zone_id' => 'The selected zone belongs to another company.',
            ]);
        }
    }

    private function assertRackScope(?int $rackId, int $warehouseId, ?int $zoneId, int $companyId): void
    {
        if ($rackId === null) {
            return;
        }

        $rack = WarehouseRack::query()->whereKey($rackId)->first(['id', 'company_id', 'warehouse_id', 'warehouse_zone_id']);

        if ($rack === null) {
            return;
        }

        if ((int) $rack->warehouse_id !== $warehouseId || (int) $rack->warehouse_zone_id !== $zoneId) {
            throw ValidationException::withMessages([
                'warehouse_rack_id' => 'The selected rack does not belong to the selected warehouse and zone.',
            ]);
        }

        if ((int) $rack->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'warehouse_rack_id' => 'The selected rack belongs to another company.',
            ]);
        }
    }

    private function warehouseCompanyId(Warehouse $warehouse): ?int
    {
        if ($warehouse->company_id !== null) {
            return (int) $warehouse->company_id;
        }

        if ($warehouse->branch_id !== null) {
            $companyId = Branch::query()->whereKey($warehouse->branch_id)->value('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        // Gudang legacy tanpa company_id/cabang dianggap milik perusahaan default agar perusahaan
        // lain tidak bisa menaruh lokasi di dalamnya.
        return app(CompanyScopeResolver::class)->defaultCompanyId();
    }

    private function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    private function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId(),
        );
    }

    private function digitInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }

        if (is_string($value) && ctype_digit($value)) {
            $int = (int) $value;

            return $int >= 1 ? $int : null;
        }

        return null;
    }
}
