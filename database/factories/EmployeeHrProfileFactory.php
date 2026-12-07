<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Support\Privacy\PiiMasker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeHrProfile>
 */
class EmployeeHrProfileFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = EmployeeHrProfile::class;

    /**
     * Kolom PII untuk satu jenis: ciphertext, last4, dan blind index. Plaintext tidak disimpan.
     *
     * @return array<string, string|null>
     */
    public static function piiColumns(string $purpose, string $plaintext): array
    {
        $normalized = PiiMasker::normalizeDigits($plaintext);

        return [
            $purpose . '_encrypted' => $plaintext,
            $purpose . '_last4' => PiiMasker::extractLast4($normalized),
            $purpose . '_hash' => PiiMasker::blindIndex($normalized, $purpose),
        ];
    }

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $nik = $this->faker->numerify('3174############');
        $npwp = $this->faker->numerify('###############');
        $bpjsKesehatan = $this->faker->numerify('0001#########');
        $bpjsKetenagakerjaan = $this->faker->numerify('###########');
        $bankAccount = $this->faker->numerify('##########');

        return [
            'employee_id' => fn () => Employee::factory()->create()->id,
            'company_id' => 1,
            'ptkp_status' => 'TK/0',
            'marital_status' => 'single',
            'dependents_count' => 0,
            'tax_calculation_method' => 'gross',
            'jkk_risk_group' => 'low',
            'is_bpjs_kesehatan_enrolled' => true,
            'is_bpjs_ketenagakerjaan_enrolled' => true,
            'bank_name' => 'Bank Central Asia',
            'bank_branch' => 'KCP Sudirman',
            'bank_account_holder' => $this->faker->name(),
            ...self::piiColumns('nik', $nik),
            ...self::piiColumns('npwp_16', $npwp),
            ...self::piiColumns('bpjs_kesehatan_no', $bpjsKesehatan),
            ...self::piiColumns('bpjs_ketenagakerjaan_no', $bpjsKetenagakerjaan),
            ...self::piiColumns('bank_account_number', $bankAccount),
        ];
    }
}
