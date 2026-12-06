<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CrmLead>
 */
class CrmLeadFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const COMPANIES = [
        'PT Sinar Mandiri Abadi',
        'CV Karya Nusantara',
        'PT Tirta Jaya Logistik',
        'PT Benua Teknik Sejahtera',
        'UD Berkah Kemasan',
        'PT Cahaya Pangan Lestari',
    ];

    /**
     * @var list<string>
     */
    private const CONTACTS = [
        'Budi Santoso',
        'Siti Rahayu',
        'Agus Setiawan',
        'Dewi Lestari',
        'Hendra Wijaya',
        'Rina Kusumawati',
    ];

    protected $model = CrmLead::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $company = fake()->randomElement(self::COMPANIES);
        $contact = fake()->randomElement(self::CONTACTS);

        return [
            'lead_number' => 'LEAD-' . date('Y') . '-' . fake()->unique()->numerify('######'),
            'branch_id' => Branch::factory(),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'owner_id' => User::factory(),
            'source' => fake()->randomElement(CrmLead::SOURCES),
            'company_name' => $company,
            'contact_name' => $contact,
            'email' => Str::slug($contact, '.') . '@example.com',
            'phone' => '08' . fake()->numerify('##########'),
            'address' => null,
            'estimated_value' => fake()->numberBetween(5, 500) * 1000000,
            'currency' => 'IDR',
            'status' => CrmLead::STATUS_NEW,
            'converted_customer_id' => null,
            'converted_opportunity_id' => null,
            'converted_at' => null,
            'notes' => null,
            'created_by' => null,
        ];
    }
}
