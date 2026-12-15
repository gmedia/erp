<?php

namespace App\Actions\FieldSales\Concerns;

use App\Exceptions\ApiErrorException;

/**
 * Validasi koordinat GPS dan akurasi Field Sales Visit (T6C-FS-PR2, #1457).
 * Dipakai sebagai pertahanan kedua di Action selain validasi FormRequest.
 */
trait ValidatesFieldSalesCoordinates
{
    protected function assertLatitude(mixed $lat): void
    {
        if (! is_numeric($lat) || ! is_finite((float) $lat) || (float) $lat < -90 || (float) $lat > 90) {
            throw ApiErrorException::translated(422, 'field_sales.invalid_coordinates', 'field_sales.invalid_coordinates');
        }
    }

    protected function assertLongitude(mixed $lng): void
    {
        if (! is_numeric($lng) || ! is_finite((float) $lng) || (float) $lng < -180 || (float) $lng > 180) {
            throw ApiErrorException::translated(422, 'field_sales.invalid_coordinates', 'field_sales.invalid_coordinates');
        }
    }

    protected function assertCoordinatesPair(mixed $lat, mixed $lng): void
    {
        $this->assertLatitude($lat);
        $this->assertLongitude($lng);
    }

    protected function assertAccuracy(mixed $accuracy): void
    {
        if ($accuracy !== null && (! is_numeric($accuracy) || ! is_finite((float) $accuracy) || (float) $accuracy < 0 || (float) $accuracy > 100000)) {
            throw ApiErrorException::translated(422, 'field_sales.invalid_coordinates', 'field_sales.invalid_coordinates');
        }
    }
}
