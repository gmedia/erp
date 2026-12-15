<?php

use App\Models\Branch;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('crm');

const OMNICHANNEL_TABLES = ['omnichannel_channels', 'omnichannel_conversations', 'omnichannel_messages'];

const OMNICHANNEL_PERMISSION_NAMES = [
    'omnichannel_inbox', 'omnichannel_inbox.create', 'omnichannel_inbox.edit', 'omnichannel_inbox.delete',
];

const OMNICHANNEL_SCHEMA_MIGRATION = '2027_03_03_000001_create_omnichannel_tables.php';

const OMNICHANNEL_PERMISSION_MIGRATION = '2027_03_03_000002_add_omnichannel_permissions.php';

/**
 * Memuat instance migrasi anonim dari berkas, supaya up()/down() bisa diuji langsung.
 */
function omnichannelMigration(string $file): Migration
{
    return require database_path('migrations/' . $file);
}

describe('Skema Omnichannel', function () {
    it('membuat ketiga tabel omnichannel beserta kolom ulid unik', function () {
        foreach (OMNICHANNEL_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue()
                ->and(Schema::hasColumn($table, 'ulid'))->toBeTrue();
        }
    });

    it('memiliki kolom inti sesuai spesifikasi T6C-PR1', function () {
        $expected = [
            'omnichannel_channels' => ['company_id', 'branch_id', 'name', 'channel_type', 'credentials', 'config', 'is_active'],
            'omnichannel_conversations' => [
                'company_id', 'branch_id', 'omnichannel_channel_id', 'contact_name', 'contact_handle',
                'crm_lead_id', 'crm_opportunity_id', 'customer_id', 'assigned_user_id',
                'status', 'unread_count', 'last_message_at',
            ],
            'omnichannel_messages' => [
                'omnichannel_conversation_id', 'direction', 'sender_name', 'sender_handle', 'body',
                'attachments', 'external_message_id', 'metadata', 'pii_redacted', 'sent_at',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column} harus ada");
            }
        }
    });

    it('menolak ulid duplikat pada ketiga tabel', function () {
        $channel = OmnichannelChannel::factory()->create();
        $conversation = OmnichannelConversation::factory()->create(['omnichannel_channel_id' => $channel->id]);
        $message = OmnichannelMessage::factory()->create(['omnichannel_conversation_id' => $conversation->id]);

        expect(fn () => OmnichannelChannel::factory()->create(['ulid' => $channel->ulid]))->toThrow(QueryException::class)
            ->and(fn () => OmnichannelConversation::factory()->create(['ulid' => $conversation->ulid]))->toThrow(QueryException::class)
            ->and(fn () => OmnichannelMessage::factory()->create(['ulid' => $message->ulid]))->toThrow(QueryException::class);
    });

    it('menolak nama kanal duplikat dalam satu perusahaan', function () {
        $channel = OmnichannelChannel::factory()->create(['name' => 'Kanal Penjualan Utama']);

        expect(fn () => OmnichannelChannel::factory()->create([
            'name' => 'Kanal Penjualan Utama',
            'company_id' => $channel->company_id,
        ]))->toThrow(QueryException::class);
    });

    it('menolak external_message_id duplikat dalam satu percakapan', function () {
        $message = OmnichannelMessage::factory()->create(['external_message_id' => 'wamid-001']);

        expect(fn () => OmnichannelMessage::factory()->create([
            'omnichannel_conversation_id' => $message->omnichannel_conversation_id,
            'external_message_id' => 'wamid-001',
        ]))->toThrow(QueryException::class);
    });

    it('mengizinkan external_message_id null berulang dalam satu percakapan', function () {
        $conversation = OmnichannelConversation::factory()->create();

        OmnichannelMessage::factory()->unsent()->create(['omnichannel_conversation_id' => $conversation->id]);
        OmnichannelMessage::factory()->unsent()->create(['omnichannel_conversation_id' => $conversation->id]);

        expect(OmnichannelMessage::query()->where('omnichannel_conversation_id', $conversation->id)->count())->toBe(2);
    });

    it('mengekspos konstanta tipe, status, dan arah yang menjadi sumber kebenaran', function () {
        expect(OmnichannelChannel::TYPES)->toBe(['whatsapp', 'email'])
            ->and(OmnichannelConversation::STATUSES)->toBe(['open', 'pending', 'closed'])
            ->and(OmnichannelMessage::DIRECTIONS)->toBe(['inbound', 'outbound']);
    });

    it('menghapus pesan saat percakapan induknya dihapus (cascade)', function () {
        $message = OmnichannelMessage::factory()->create();
        $conversationId = $message->omnichannel_conversation_id;

        OmnichannelConversation::query()->whereKey($conversationId)->delete();

        expect(OmnichannelMessage::query()->whereKey($message->id)->exists())->toBeFalse();
    });

    it('menghapus percakapan saat kanalnya dihapus (cascade)', function () {
        $conversation = OmnichannelConversation::factory()->create();

        OmnichannelChannel::query()->whereKey($conversation->omnichannel_channel_id)->delete();

        expect(OmnichannelConversation::query()->whereKey($conversation->id)->exists())->toBeFalse();
    });

    it('menolak menghapus perusahaan yang masih punya kanal (restrictOnDelete)', function () {
        $channel = OmnichannelChannel::factory()->create();

        expect(fn () => DB::table('companies')->where('id', $channel->company_id)->delete())
            ->toThrow(QueryException::class);
    });

    it('menolak menghapus cabang yang masih dipakai kanal (restrictOnDelete)', function () {
        $branch = Branch::factory()->create();
        OmnichannelChannel::factory()->forBranch($branch)->create();

        expect(fn () => DB::table('branches')->where('id', $branch->id)->delete())
            ->toThrow(QueryException::class);
    });
});

describe('Rute ULID Omnichannel', function () {
    it('memakai kolom ulid sebagai route key pada ketiga model', function () {
        foreach ([OmnichannelChannel::class, OmnichannelConversation::class, OmnichannelMessage::class] as $model) {
            expect((new $model)->getRouteKeyName())->toBe('ulid');
        }
    });

    it('menyelesaikan route binding lewat ulid', function () {
        $conversation = OmnichannelConversation::factory()->create();

        $resolved = OmnichannelConversation::query()
            ->where('ulid', $conversation->ulid)
            ->firstOrFail();

        expect($resolved->is($conversation))->toBeTrue()
            ->and($conversation->getRouteKey())->toBe($conversation->ulid);
    });

    it('menghasilkan ulid valid 26 karakter saat dibuat', function () {
        $channel = OmnichannelChannel::factory()->create();

        expect(Str::isUlid($channel->ulid))->toBeTrue()
            ->and(strlen($channel->ulid))->toBe(26);
    });
});

describe('Model Omnichannel: relasi dan casts', function () {
    it('mendefinisikan relasi channel, conversations, messages, lead, opportunity, customer, dan assignee', function () {
        $channel = new OmnichannelChannel;
        $conversation = new OmnichannelConversation;
        $message = new OmnichannelMessage;

        expect($channel->conversations())->toBeInstanceOf(HasMany::class)
            ->and($channel->company())->toBeInstanceOf(BelongsTo::class)
            ->and($channel->branch())->toBeInstanceOf(BelongsTo::class)
            ->and($conversation->channel())->toBeInstanceOf(BelongsTo::class)
            ->and($conversation->messages())->toBeInstanceOf(HasMany::class)
            ->and($conversation->lead())->toBeInstanceOf(BelongsTo::class)
            ->and($conversation->opportunity())->toBeInstanceOf(BelongsTo::class)
            ->and($conversation->customer())->toBeInstanceOf(BelongsTo::class)
            ->and($conversation->assignee())->toBeInstanceOf(BelongsTo::class)
            ->and($message->conversation())->toBeInstanceOf(BelongsTo::class);
    });

    it('menghubungkan percakapan ke kanal, prospek, peluang, pelanggan, dan petugas', function () {
        $lead = CrmLead::factory()->create();
        $opportunity = CrmOpportunity::factory()->create(['branch_id' => $lead->branch_id]);
        $customer = Customer::factory()->create(['branch_id' => $lead->branch_id]);
        $user = User::factory()->create();
        $channel = OmnichannelChannel::factory()->create();

        $conversation = OmnichannelConversation::factory()->create([
            'omnichannel_channel_id' => $channel->id,
            'crm_lead_id' => $lead->id,
            'crm_opportunity_id' => $opportunity->id,
            'customer_id' => $customer->id,
            'assigned_user_id' => $user->id,
        ]);

        expect($conversation->channel->is($channel))->toBeTrue()
            ->and($conversation->lead->is($lead))->toBeTrue()
            ->and($conversation->opportunity->is($opportunity))->toBeTrue()
            ->and($conversation->customer->is($customer))->toBeTrue()
            ->and($conversation->assignee->is($user))->toBeTrue()
            ->and($channel->conversations->pluck('id')->all())->toContain($conversation->id);
    });

    it('menghubungkan pesan ke percakapan induknya', function () {
        $conversation = OmnichannelConversation::factory()->create();
        $message = OmnichannelMessage::factory()->forConversation($conversation)->create();

        expect($message->conversation->is($conversation))->toBeTrue()
            ->and($conversation->messages->pluck('id')->all())->toContain($message->id);
    });

    it('mengenkripsi kredensial di basis data namun mengembalikannya sebagai array', function () {
        $credentials = ['access_token' => 'rahasia-contoh-123', 'phone_number_id' => '100200300'];
        $channel = OmnichannelChannel::factory()->create(['credentials' => $credentials]);

        $raw = DB::table('omnichannel_channels')->where('id', $channel->id)->value('credentials');

        expect($raw)->toBeString()
            ->and($raw)->not->toContain('rahasia-contoh-123')
            ->and($channel->fresh()->credentials)->toBe($credentials);
    });

    it('menyembunyikan kredensial dari serialisasi JSON', function () {
        $channel = OmnichannelChannel::factory()->create(['credentials' => ['access_token' => 'rahasia']]);

        expect($channel->toArray())->not->toHaveKey('credentials')
            ->and($channel->toJson())->not->toContain('rahasia');
    });

    it('mengubah tipe kolom sesuai casts', function () {
        $channel = OmnichannelChannel::factory()->create([
            'is_active' => 1,
            'config' => ['folder' => 'INBOX'],
        ]);
        $conversation = OmnichannelConversation::factory()->create([
            'unread_count' => '3',
            'last_message_at' => '2027-03-03 10:00:00',
        ]);
        $message = OmnichannelMessage::factory()->create([
            'pii_redacted' => 1,
            'attachments' => ['a.pdf'],
            'metadata' => ['provider' => 'cloud_api'],
            'sent_at' => '2027-03-03 10:05:00',
        ]);

        $channel->refresh();
        $conversation->refresh();
        $message->refresh();

        expect($channel->is_active)->toBeTrue()
            ->and($channel->config)->toBe(['folder' => 'INBOX'])
            ->and($conversation->unread_count)->toBe(3)
            ->and($conversation->last_message_at)->toBeInstanceOf(DateTimeInterface::class)
            ->and($message->pii_redacted)->toBeTrue()
            ->and($message->attachments)->toBe(['a.pdf'])
            ->and($message->metadata)->toBe(['provider' => 'cloud_api'])
            ->and($message->sent_at)->toBeInstanceOf(DateTimeInterface::class);
    });
});

describe('Factory Omnichannel', function () {
    it('membuat kanal whatsapp dan email dengan tipe yang benar', function () {
        $wa = OmnichannelChannel::factory()->whatsapp()->create();
        $mail = OmnichannelChannel::factory()->email()->create();

        expect($wa->channel_type)->toBe(OmnichannelChannel::TYPE_WHATSAPP)
            ->and($mail->channel_type)->toBe(OmnichannelChannel::TYPE_EMAIL)
            ->and($mail->credentials)->toHaveKey('imap_password');
    });

    it('membuat kanal nonaktif lewat state inactive', function () {
        expect(OmnichannelChannel::factory()->inactive()->create()->is_active)->toBeFalse();
    });

    it('membuat pesan inbound dan outbound lewat state', function () {
        $in = OmnichannelMessage::factory()->inbound()->create();
        $out = OmnichannelMessage::factory()->outbound()->create();

        expect($in->direction)->toBe(OmnichannelMessage::DIRECTION_INBOUND)
            ->and($out->direction)->toBe(OmnichannelMessage::DIRECTION_OUTBOUND)
            ->and($out->sender_handle)->toBeNull();
    });

    it('membuat percakapan closed dan pending lewat state', function () {
        expect(OmnichannelConversation::factory()->closed()->create()->status)->toBe(OmnichannelConversation::STATUS_CLOSED)
            ->and(OmnichannelConversation::factory()->pending()->create()->status)->toBe(OmnichannelConversation::STATUS_PENDING);
    });

    it('menyamakan company_id dan branch_id percakapan dengan kanalnya', function () {
        $branch = Branch::factory()->create();
        $channel = OmnichannelChannel::factory()->forBranch($branch)->create();

        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create();

        expect($conversation->branch_id)->toBe($branch->id)
            ->and($conversation->company_id)->toBe($channel->company_id);
    });
});

describe('Izin Omnichannel', function () {
    it('mendaftarkan induk dan tiga anak izin omnichannel_inbox', function () {
        expect(Permission::query()->whereIn('name', OMNICHANNEL_PERMISSION_NAMES)->count())->toBe(4);

        $parent = Permission::query()->where('name', 'omnichannel_inbox')->firstOrFail();

        expect($parent->parent_id)->toBeNull()
            ->and($parent->display_name)->toBe('Omnichannel Inbox');

        foreach (['create', 'edit', 'delete'] as $action) {
            $child = Permission::query()->where('name', "omnichannel_inbox.{$action}")->firstOrFail();

            expect($child->parent_id)->toBe($parent->id);
        }
    });

    it('migrasi izin idempoten saat dijalankan ulang', function () {
        $migration = omnichannelMigration(OMNICHANNEL_PERMISSION_MIGRATION);
        $firstCount = Permission::query()->whereIn('name', OMNICHANNEL_PERMISSION_NAMES)->count();

        $migration->up();

        expect(Permission::query()->whereIn('name', OMNICHANNEL_PERMISSION_NAMES)->count())
            ->toBe($firstCount)
            ->and($firstCount)->toBe(4);
    });

    it('down() migrasi izin menghapus seluruh izin omnichannel', function () {
        $migration = omnichannelMigration(OMNICHANNEL_PERMISSION_MIGRATION);

        try {
            $migration->down();

            expect(Permission::query()->whereIn('name', OMNICHANNEL_PERMISSION_NAMES)->count())->toBe(0);
        } finally {
            $migration->up();
        }

        expect(Permission::query()->whereIn('name', OMNICHANNEL_PERMISSION_NAMES)->count())->toBe(4);
    });

    it('down() migrasi skema menghapus tabel omnichannel lalu up() memulihkannya', function () {
        $migration = omnichannelMigration(OMNICHANNEL_SCHEMA_MIGRATION);

        try {
            $migration->down();

            foreach (OMNICHANNEL_TABLES as $table) {
                expect(Schema::hasTable($table))->toBeFalse();
            }
        } finally {
            if (! Schema::hasTable('omnichannel_channels')) {
                $migration->up();
            }
        }

        foreach (OMNICHANNEL_TABLES as $table) {
            expect(Schema::hasTable($table))->toBeTrue();
        }
    });
});
