<?php

namespace App\Exports\Concerns;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

abstract class AbstractActionCollectionExport implements FromCollection, ShouldAutoSize, WithCustomValueBinder, WithStyles
{
    use WritesTextCells;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(protected array $filters = [])
    {
        $this->filters = $this->prepareFilters($filters);
    }

    public function collection(): Collection
    {
        $action = app($this->actionClass());
        $requestClass = $this->requestClass();
        $request = new $requestClass;
        $request->merge($this->filters);

        return $this->transformActionResult($this->runAction($action, $request));
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected function prepareFilters(array $filters): array
    {
        return $filters;
    }

    /**
     * Memanggil Action. Export yang dibatasi perusahaan aktif (T4D-PR3b, #1121) menimpa metode ini.
     */
    protected function runAction(object $action, object $request): mixed
    {
        return $action->execute($request);
    }

    protected function transformActionResult(mixed $result): Collection
    {
        if ($result instanceof Collection) {
            return $result;
        }

        return collect($result);
    }

    /**
     * @return class-string
     */
    abstract protected function actionClass(): string;

    /**
     * @return class-string
     */
    abstract protected function requestClass(): string;
}
