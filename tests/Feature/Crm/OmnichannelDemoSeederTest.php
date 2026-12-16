<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Models\User;
use Database\Seeders\DemoOmnichannelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * @return array{company: Company, branch: Branch, users: list<User>}
 */
function omnichannelDemoSetup(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create([
            'name' => 'PT Sinar Nusantara',
            'is_default' => true,
        ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Kantor Pusat',
    ]);
    Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Jakarta Selatan',
    ]);

    $users = [];

    foreach (range(1, 4) as $index) {
        $user = User::factory()->create([
            'name' => 'Pengguna Operasional ' . $index,
            'email' => 'pengguna.' . $index . '@example.com',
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

    foreach (range(1, 2) as $index) {
        Customer::factory()->create([
            'name' => 'PT Pelanggan Nusantara ' . $index,
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);
        CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'owner_id' => $users[0]->id,
        ]);
        CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'owner_id' => $users[0]->id,
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'users' => $users,
    ];
}

/**
 * @return array{channels: int, conversations: int, messages: int}
 */
function omnichannelDemoCounts(): array
{
    return [
        'channels' => OmnichannelChannel::query()->count(),
        'conversations' => OmnichannelConversation::query()->count(),
        'messages' => OmnichannelMessage::query()->count(),
    ];
}

it('mengisi kanal, percakapan, dan pesan omnichannel demo yang realistis serta idempoten', function () {
    $world = omnichannelDemoSetup();

    $this->seed(DemoOmnichannelSeeder::class);

    $counts = omnichannelDemoCounts();

    expect($counts)->toBe([
        'channels' => 3,
        'conversations' => 4,
        'messages' => 12,
    ]);

    $channels = OmnichannelChannel::query()->orderBy('name')->get();

    expect($channels->where('is_active', true))->toHaveCount(2)
        ->and($channels->where('is_active', false))->toHaveCount(1)
        ->and($channels->pluck('channel_type')->unique()->sort()->values()->all())
        ->toBe([OmnichannelChannel::TYPE_EMAIL, OmnichannelChannel::TYPE_WHATSAPP]);

    foreach ($channels as $channel) {
        expect($channel->company_id)->toBe($world['company']->id)
            ->and($channel->branch_id)->not->toBeNull()
            ->and($channel->credentials)->toBeArray()
            ->and($channel->credentials)->not->toBeEmpty()
            ->and($channel->toArray())->not->toHaveKey('credentials')
            ->and(Str::isUlid($channel->ulid))->toBeTrue()
            ->and(strlen($channel->ulid))->toBe(26);

        $rawCredentials = DB::table('omnichannel_channels')->where('id', $channel->id)->value('credentials');

        expect($rawCredentials)->toBeString();

        foreach ($channel->credentials as $value) {
            if (is_string($value) && $value !== '') {
                expect($rawCredentials)->not->toContain($value);
            }
        }
    }

    $conversations = OmnichannelConversation::query()
        ->with(['messages', 'channel', 'assignee'])
        ->get();

    expect($conversations->pluck('status')->unique()->sort()->values()->all())
        ->toBe([
            OmnichannelConversation::STATUS_CLOSED,
            OmnichannelConversation::STATUS_OPEN,
            OmnichannelConversation::STATUS_PENDING,
        ])
        ->and($conversations->pluck('contact_name')->unique()->count())->toBe(4);

    foreach ($conversations as $conversation) {
        $latest = $conversation->messages->sortByDesc('sent_at')->first();

        expect($conversation->company_id)->toBe($world['company']->id)
            ->and($conversation->channel)->not->toBeNull()
            ->and($conversation->assignee)->not->toBeNull()
            ->and($conversation->messages)->toHaveCount(3)
            ->and($conversation->last_message_at)->not->toBeNull()
            ->and($conversation->last_message_at?->equalTo($latest?->sent_at))->toBeTrue()
            ->and(Str::isUlid($conversation->ulid))->toBeTrue();

        foreach ($conversation->messages as $message) {
            expect($message->body)->not->toBeEmpty()
                ->and($message->external_message_id)->not->toBeEmpty()
                ->and($message->sent_at)->not->toBeNull()
                ->and(Str::isUlid($message->ulid))->toBeTrue();
        }
    }

    expect(OmnichannelMessage::query()->where('direction', OmnichannelMessage::DIRECTION_INBOUND)->exists())->toBeTrue()
        ->and(OmnichannelMessage::query()->where('direction', OmnichannelMessage::DIRECTION_OUTBOUND)->exists())->toBeTrue()
        ->and(OmnichannelConversation::query()->whereNotNull('crm_lead_id')->exists())->toBeTrue()
        ->and(OmnichannelConversation::query()->whereNotNull('crm_opportunity_id')->exists())->toBeTrue()
        ->and(OmnichannelConversation::query()->whereNotNull('customer_id')->exists())->toBeTrue();

    $visibleTexts = collect()
        ->merge($channels->pluck('name'))
        ->merge($channels->flatMap(fn (OmnichannelChannel $channel): array => array_values(array_filter(
            $channel->config ?? [],
            'is_string',
        ))))
        ->merge($conversations->pluck('contact_name'))
        ->merge($conversations->pluck('contact_handle'))
        ->merge(OmnichannelMessage::query()->pluck('body'))
        ->merge(OmnichannelMessage::query()->pluck('sender_name')->filter())
        ->filter()
        ->implode(' | ');

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'] as $word) {
        expect(mb_strtolower($visibleTexts))->not->toContain($word);
    }

    $this->seed(DemoOmnichannelSeeder::class);

    expect(omnichannelDemoCounts())->toBe($counts);

    $viewer = createTestUserWithPermissions(['omnichannel_inbox', 'view_all_branches']);
    Sanctum::actingAs($viewer, ['*']);

    getJson('/api/omnichannel/channels?per_page=50')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    getJson('/api/omnichannel/conversations?per_page=50')
        ->assertOk()
        ->assertJsonCount(4, 'data');
});

it('tidak gagal saat prasyarat data demo belum tersedia', function () {
    $this->seed(DemoOmnichannelSeeder::class);

    expect(omnichannelDemoCounts())->toBe([
        'channels' => 0,
        'conversations' => 0,
        'messages' => 0,
    ]);
});
