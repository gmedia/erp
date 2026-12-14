<?php

namespace Database\Factories;

use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BiometricAttendanceLog>
 */
class BiometricAttendanceLogFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = BiometricAttendanceLog::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $device = BiometricDevice::factory()->create();
        $punchedAt = $this->faker->dateTimeBetween('-30 days', 'now');
        $employeeCode = 'EMP-' . $this->faker->unique()->numerify('#####');

        return [
            'company_id' => $device->company_id,
            'biometric_device_id' => $device->id,
            'employee_id' => null,
            'employee_code' => $employeeCode,
            'punched_at' => $punchedAt,
            'direction' => BiometricAttendanceLog::DIRECTION_IN,
            'dedupe_hash' => hash('sha256', implode('|', [$device->id, $employeeCode, $punchedAt->format('Y-m-d H:i:s'), BiometricAttendanceLog::DIRECTION_IN, $this->faker->unique()->uuid()])),
            'raw_payload' => null,
            'attendance_record_id' => null,
            'processed_at' => null,
            'error_code' => null,
        ];
    }
}
