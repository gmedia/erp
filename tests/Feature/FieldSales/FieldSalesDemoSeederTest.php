<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Database\Seeders\DemoFieldSalesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('field-sales');

/**
 * @return array{company: Company, branch: Branch, users: list<User>, customers: list<Customer>, leads: list<CrmLead>}
 */
function fieldSalesDemoSetup(): array
{
    $company = Company::factory()->create([
        'name' => 'PT Sinar Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Kantor Jakarta',
    ]);

    $users = [];

    for ($index = 1; $index <= 5; $index++) {
        $user = User::factory()->create([
            'name' => 'Sales Lapangan ' . $index,
            'email' => 'sales.lapangan.' . $index . '@example.com',
        ]);
        $employee = Employee::factory()->create([
            'user_id' => $user->id,
            'employee_id' => sprintf('EMP-%06d', $index),
            'name' => $user->name,
            'email' => $user->email,
        ]);
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
        $users[] = $user;
    }

    $customers = [];
    $customerNames = ['PT Mitra Boga Nusantara', 'CV Karya Mandiri Teknik', 'PT Cipta Logistik Prima'];

    foreach ($customerNames as $name) {
        $customers[] = Customer::factory()->create([
            'name' => $name,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);
    }

    $leads = [];
    $leadCompanies = ['PT Surya Tekstil Indonesia', 'PT Bumi Agro Lestari', 'CV Berkah Printing'];

    foreach ($leadCompanies as $index => $name) {
        $leads[] = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'owner_id' => $users[0]->id,
            'company_name' => $name,
            'contact_name' => ['Dewi Lestari', 'Hendra Wijaya', 'Rina Marlina'][$index],
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'users' => $users,
        'customers' => $customers,
        'leads' => $leads,
    ];
}

it('mengisi kunjungan Field Sales demo yang realistis dan idempoten', function () {
    $world = fieldSalesDemoSetup();

    $this->seed(DemoFieldSalesSeeder::class);

    $visitCount = FieldSalesVisit::query()->count();
    $photoCount = FieldSalesVisitPhoto::query()->count();

    expect($visitCount)->toBe(7)
        ->and($photoCount)->toBe(5)
        ->and(FieldSalesVisit::query()->distinct()->orderBy('status')->pluck('status')->all())
        ->toBe([
            FieldSalesVisit::STATUS_CANCELLED,
            FieldSalesVisit::STATUS_CHECKED_IN,
            FieldSalesVisit::STATUS_COMPLETED,
            FieldSalesVisit::STATUS_PLANNED,
        ]);

    $activeVisits = FieldSalesVisit::query()
        ->where('status', FieldSalesVisit::STATUS_CHECKED_IN)
        ->get();

    expect($activeVisits)->toHaveCount(1)
        ->and($activeVisits->first()?->check_out_at)->toBeNull()
        ->and(FieldSalesVisit::query()
            ->where('status', FieldSalesVisit::STATUS_CHECKED_IN)
            ->selectRaw('sales_user_id, COUNT(*) as total')
            ->groupBy('sales_user_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists())->toBeFalse();

    foreach (FieldSalesVisit::query()->with(['customer', 'crmLead'])->get() as $visit) {
        expect($visit->company_id)->toBe($world['company']->id)
            ->and($visit->branch_id)->toBe($world['branch']->id)
            ->and($visit->purpose)->not->toBeEmpty()
            ->and($visit->notes)->not->toBeEmpty()
            ->and($visit->consent_given_at)->not->toBeNull()
            ->and($visit->retention_until)->not->toBeNull()
            ->and($visit->retention_until?->format('Y-m-d'))
            ->toBe($visit->check_in_at->copy()->addMonths(24)->toDateString())
            ->and((float) $visit->check_in_lat)->toBeGreaterThanOrEqual(-11.1)
            ->and((float) $visit->check_in_lat)->toBeLessThanOrEqual(6.1)
            ->and((float) $visit->check_in_lng)->toBeGreaterThanOrEqual(94.9)
            ->and((float) $visit->check_in_lng)->toBeLessThanOrEqual(141.1);

        if ($visit->status === FieldSalesVisit::STATUS_COMPLETED) {
            expect($visit->check_out_at)->not->toBeNull()
                ->and($visit->check_out_lat)->not->toBeNull()
                ->and($visit->check_out_lng)->not->toBeNull();
        }

        if ($visit->status === FieldSalesVisit::STATUS_CANCELLED) {
            expect($visit->check_out_at)->toBeNull()
                ->and($visit->check_out_lat)->toBeNull()
                ->and($visit->check_out_lng)->toBeNull();
        }

        if ($visit->status === FieldSalesVisit::STATUS_PLANNED) {
            expect($visit->check_out_at)->toBeNull()
                ->and($visit->check_out_lat)->toBeNull()
                ->and($visit->check_out_lng)->toBeNull()
                ->and($visit->photos)->toHaveCount(0);
        }

        if ($visit->customer_id !== null) {
            expect($visit->customer?->branch_id)->toBe($world['branch']->id);
        }

        if ($visit->crm_lead_id !== null) {
            expect($visit->crmLead?->branch_id)->toBe($world['branch']->id)
                ->and($visit->crmLead?->company_id)->toBe($world['company']->id);
        }
    }

    expect(FieldSalesVisit::query()->whereNotNull('customer_id')->exists())->toBeTrue()
        ->and(FieldSalesVisit::query()->whereNotNull('crm_lead_id')->exists())->toBeTrue();

    foreach (FieldSalesVisitPhoto::query()->get() as $photo) {
        expect($photo->path)->toStartWith('field-sales/visit-photos/')
            ->and($photo->original_name)->not->toBeEmpty()
            ->and($photo->mime_type)->toBe('image/jpeg')
            ->and($photo->size_bytes)->toBeGreaterThan(0)
            ->and($photo->taken_at)->not->toBeNull()
            ->and($photo->lat)->not->toBeNull()
            ->and($photo->lng)->not->toBeNull();
    }

    $texts = collect()
        ->merge(FieldSalesVisit::query()->get(['purpose', 'notes'])->flatMap(
            fn (FieldSalesVisit $row): array => [$row->purpose, $row->notes],
        ))
        ->merge(FieldSalesVisitPhoto::query()->get(['path', 'original_name'])->flatMap(
            fn (FieldSalesVisitPhoto $row): array => [$row->path, $row->original_name],
        ));

    foreach ($texts as $text) {
        foreach (['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'] as $word) {
            expect(mb_strtolower((string) $text))->not->toContain($word);
        }
    }

    foreach (FieldSalesVisit::query()->pluck('ulid') as $ulid) {
        expect(strlen($ulid))->toBe(26)
            ->and(Str::isUlid($ulid))->toBeTrue();
    }

    $this->seed(DemoFieldSalesSeeder::class);

    expect(FieldSalesVisit::query()->count())->toBe($visitCount)
        ->and(FieldSalesVisitPhoto::query()->count())->toBe($photoCount);
});

it('tidak gagal saat prasyarat data demo belum tersedia', function () {
    $this->seed(DemoFieldSalesSeeder::class);

    expect(FieldSalesVisit::query()->count())->toBe(0)
        ->and(FieldSalesVisitPhoto::query()->count())->toBe(0);
});
