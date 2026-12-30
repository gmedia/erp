<?php

namespace App\Actions\Units;

use App\Actions\Concerns\SimpleCrudIndexAction;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;

class IndexUnitsAction extends SimpleCrudIndexAction
{
    private ?Product $product = null;

    private bool $stockUnitOnly = false;

    public function execute(FormRequest $request): LengthAwarePaginator|Collection
    {
        if ($request->filled('product_id')) {
            $this->product = Product::query()->with('unitConversions')->find((int) $request->get('product_id'));
            $this->stockUnitOnly = filter_var($request->get('stock_unit_only'), FILTER_VALIDATE_BOOLEAN);
        }

        $units = parent::execute($request);

        if ($this->product !== null) {
            $factors = $this->product->unitConversions->pluck('factor', 'unit_id');

            foreach ($units as $unit) {
                $unit->setAttribute('conversion_factor', (string) ($factors[$unit->getKey()] ?? '1.0000'));
            }
        }

        return $units;
    }

    protected function getModelClass(): string
    {
        return Unit::class;
    }

    protected function createQuery(): Builder
    {
        $query = parent::createQuery();

        if ($this->product === null) {
            return $query;
        }

        return $query->whereIn('id', [
            $this->product->unit_id,
            ...($this->stockUnitOnly ? [] : $this->product->unitConversions->pluck('unit_id')->all()),
        ]);
    }
}
