<?php

use App\Exceptions\ApiErrorException;
use App\Http\Requests\PurchaseOrders\IndexPurchaseOrderRequest;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\User;
use App\Services\Assistant\Tools\AbstractAssistantTool;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\ReportLinkTool;
use App\Services\Assistant\Tools\ToolInvocationResult;
use App\Services\Assistant\Tools\ToolNotFoundException;
use App\Services\Assistant\Tools\ToolRegistry;
use App\Services\Assistant\Tools\ToolRequestFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * User dengan employee dan izin tertentu. Mandiri: tidak memakai data test lain.
 *
 * @param  list<string>  $permissions
 */
function makeAssistantUser(array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id;
    }

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

/**
 * Tool uji konfigurabel. Argumen default menolak properti di luar schema.
 *
 * @param  array<string, mixed>|null  $schema
 */
function makeFakeTool(
    string $name = 'fake_tool',
    array $permissionsAny = ['fake_permission'],
    bool $requiresAuthOnly = false,
    string $scopeMode = 'none',
    ?array $schema = null,
): AssistantTool {
    return new class($name, $permissionsAny, $requiresAuthOnly, $scopeMode, $schema) extends AbstractAssistantTool implements AssistantTool
    {
        public function __construct(
            private readonly string $toolName,
            private readonly array $perms,
            private readonly bool $authOnly,
            private readonly string $scope,
            private readonly ?array $schema,
        ) {}

        public function name(): string
        {
            return $this->toolName;
        }

        public function description(): string
        {
            return 'Fake tool for tests.';
        }

        public function inputSchema(): array
        {
            return $this->schema ?? [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['text'],
                'properties' => [
                    'text' => ['type' => 'string'],
                    'limit' => ['type' => 'integer'],
                ],
            ];
        }

        public function permissionsAny(): array
        {
            return $this->perms;
        }

        public function requiresAuthOnly(): bool
        {
            return $this->authOnly;
        }

        public function scopeMode(): string
        {
            return $this->scope;
        }

        public function invoke(User $user, array $args): ToolInvocationResult
        {
            return new ToolInvocationResult(
                data: ['echo' => $args['text'] ?? null],
                rowCount: 1,
                redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
            );
        }
    };
}

describe('ToolRegistry::register', function () {
    it('menolak tool tanpa izin dan tanpa requiresAuthOnly', function () {
        $registry = new ToolRegistry;

        expect(fn () => $registry->register(makeFakeTool(permissionsAny: [])))
            ->toThrow(InvalidArgumentException::class, 'permissionsAny()');
    });

    it('menerima tool requiresAuthOnly walau permissionsAny kosong', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: [], requiresAuthOnly: true));

        expect($registry->get('fake_tool'))->not->toBeNull();
    });

    it('menolak scopeMode yang tidak dikenal', function () {
        $registry = new ToolRegistry;

        expect(fn () => $registry->register(makeFakeTool(scopeMode: 'global')))
            ->toThrow(InvalidArgumentException::class, 'scopeMode');
    });

    it('menerima ketiga scopeMode yang valid', function (string $mode) {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(scopeMode: $mode));

        expect($registry->get('fake_tool')?->scopeMode())->toBe($mode);
    })->with(['none', 'branch', 'owner']);

    it('menolak schema tanpa additionalProperties false', function () {
        $registry = new ToolRegistry;
        $schema = ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]];

        expect(fn () => $registry->register(makeFakeTool(schema: $schema)))
            ->toThrow(InvalidArgumentException::class, 'additionalProperties');
    });

    it('menolak schema dengan additionalProperties true', function () {
        $registry = new ToolRegistry;
        $schema = ['type' => 'object', 'additionalProperties' => true, 'properties' => []];

        expect(fn () => $registry->register(makeFakeTool(schema: $schema)))
            ->toThrow(InvalidArgumentException::class, 'additionalProperties');
    });

    it('menolak nama tool duplikat', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool());

        expect(fn () => $registry->register(makeFakeTool()))
            ->toThrow(InvalidArgumentException::class, 'sudah terdaftar');
    });
});

describe('ToolRegistry::toolsForUser', function () {
    it('hanya menampilkan tool yang lolos authorize', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(name: 'allowed_tool', permissionsAny: ['fake_permission']));
        $registry->register(makeFakeTool(name: 'hidden_tool', permissionsAny: ['other_permission']));

        $user = makeAssistantUser(['fake_permission']);
        $definitions = $registry->toolsForUser($user);

        expect(array_column(array_column($definitions, 'function'), 'name'))->toBe(['allowed_tool']);
        expect($definitions[0]['type'])->toBe('function');
        expect($definitions[0]['function']['parameters']['additionalProperties'])->toBeFalse();
    });

    it('menyembunyikan seluruh tool dari user tanpa employee', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        $user = User::factory()->create();

        expect($registry->toolsForUser($user))->toBe([]);
    });

    it('menampilkan tool requiresAuthOnly untuk semua user', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(name: 'public_tool', permissionsAny: [], requiresAuthOnly: true));

        $user = User::factory()->create();

        expect(array_column(array_column($registry->toolsForUser($user), 'function'), 'name'))->toBe(['public_tool']);
    });
});

describe('ToolRegistry::invoke', function () {
    it('melempar exception terketik untuk tool tak terdaftar', function () {
        $registry = new ToolRegistry;

        expect(fn () => $registry->invoke('missing', makeAssistantUser(), []))
            ->toThrow(ToolNotFoundException::class);
    });

    it('menolak 403 bila user tidak punya izin', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        $thrown = null;

        try {
            $registry->invoke('fake_tool', makeAssistantUser(), ['text' => 'halo']);
        } catch (ApiErrorException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(ApiErrorException::class)
            ->and($thrown?->getStatusCode())->toBe(403)
            ->and($thrown?->errorCode)->toBe('permission.denied');
    });

    it('mengecek ulang authorize sebelum invoke walau tool sudah terlihat di toolsForUser', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        $granted = makeAssistantUser(['fake_permission']);
        $revoked = makeAssistantUser([]);

        expect(array_column(array_column($registry->toolsForUser($granted), 'function'), 'name'))->toBe(['fake_tool']);
        expect($registry->toolsForUser($revoked))->toBe([]);

        expect(fn () => $registry->invoke('fake_tool', $revoked, ['text' => 'x']))
            ->toThrow(ApiErrorException::class);
    });

    it('menolak argumen di luar schema (additionalProperties false)', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        expect(fn () => $registry->invoke('fake_tool', makeAssistantUser(['fake_permission']), [
            'text' => 'ok',
            'sql' => 'drop table users',
        ]))->toThrow(ValidationException::class);
    });

    it('menolak argumen wajib yang hilang', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        expect(fn () => $registry->invoke('fake_tool', makeAssistantUser(['fake_permission']), []))
            ->toThrow(ValidationException::class);
    });

    it('menolak tipe argumen yang salah', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        expect(fn () => $registry->invoke('fake_tool', makeAssistantUser(['fake_permission']), [
            'text' => 123,
        ]))->toThrow(ValidationException::class);
    });

    it('menjalankan tool bila argumen dan izin valid', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['fake_permission']));

        $result = $registry->invoke('fake_tool', makeAssistantUser(['fake_permission']), ['text' => 'halo', 'limit' => 5]);

        expect($result->data)->toBe(['echo' => 'halo'])
            ->and($result->rowCount)->toBe(1)
            ->and($result->redactedArguments)->toBe(['text' => ['len' => 4, 'sha256_8' => substr(hash('sha256', 'halo'), 0, 8)], 'limit' => 5]);
    });

    it('menerima izin OR: cukup salah satu permissionsAny', function () {
        $registry = new ToolRegistry;
        $registry->register(makeFakeTool(permissionsAny: ['perm_a', 'perm_b']));

        expect($registry->toolsForUser(makeAssistantUser(['perm_b'])))->toHaveCount(1);
        expect($registry->toolsForUser(makeAssistantUser(['perm_c'])))->toHaveCount(0);
    });
});

describe('ToolInvocationResult sanitasi', function () {
    it('memotong teks bebas ke maksimal 200 karakter', function () {
        $long = str_repeat('ā', 500);

        $truncated = ToolInvocationResult::truncateUntrustedText($long);

        expect(mb_strlen($truncated))->toBe(200);
    });

    it('membiarkan teks pendek apa adanya dan menormalkan spasi', function () {
        expect(ToolInvocationResult::truncateUntrustedText("  catatan   user \n baru  "))->toBe('catatan user baru')
            ->and(ToolInvocationResult::truncateUntrustedText(null))->toBe('');
    });

    it('mereduksi string bebas menjadi len dan sha256_8, dan menyimpan ID serta enum apa adanya', function () {
        $args = [
            'query' => 'cari sesuatu',
            'branch_id' => 7,
            'status' => 'draft',
            'is_active' => true,
            'amount' => 12.5,
            'note' => null,
            'long_text' => str_repeat('x', 65),
        ];

        $redacted = ToolInvocationResult::redactArgumentsForLog($args);

        expect($redacted['query'])->toBe(['len' => 12, 'sha256_8' => substr(hash('sha256', 'cari sesuatu'), 0, 8)])
            ->and($redacted['branch_id'])->toBe(7)
            ->and($redacted['status'])->toBe('draft')
            ->and($redacted['is_active'])->toBeTrue()
            ->and($redacted['amount'])->toBe(12.5)
            ->and($redacted['note'])->toBeNull()
            ->and($redacted['long_text'])->toBe(['len' => 65, 'sha256_8' => substr(hash('sha256', str_repeat('x', 65)), 0, 8)]);
    });
});

describe('ToolRequestFactory', function () {
    it('membangun FormRequest nyata dan memanggil prepareForValidation saat Auth::user() null', function () {
        $user = makeAssistantUser();
        Auth::logout();

        expect(Auth::user())->toBeNull();

        // status string tunggal dinormalkan menjadi array oleh prepareForValidation().
        $request = app(ToolRequestFactory::class)->make(IndexPurchaseOrderRequest::class, ['status' => 'draft'], $user);

        expect($request)->toBeInstanceOf(IndexPurchaseOrderRequest::class)
            ->and($request->input('status'))->toBe(['draft'])
            ->and($request->user()?->id)->toBe($user->id);
    });

    it('menerima input valid tanpa ValidationException', function () {
        $user = makeAssistantUser();
        Auth::logout();

        $request = app(ToolRequestFactory::class)->make(IndexPurchaseOrderRequest::class, [
            'search' => 'PO',
            'status' => ['draft', 'confirmed'],
        ], $user);

        expect($request->validated())->toHaveKey('search');
    });

    it('melempar ValidationException untuk input tidak valid', function () {
        $user = makeAssistantUser();
        Auth::logout();

        expect(fn () => app(ToolRequestFactory::class)->make(IndexPurchaseOrderRequest::class, [
            'status' => ['bukan_status'],
        ], $user))->toThrow(ValidationException::class);
    });

    it('tidak mewarisi query dari request global', function () {
        $user = makeAssistantUser();
        Auth::logout();

        // Request ambient yang membawa filter yang TIDAK boleh ikut ke tool.
        request()->merge(['search' => 'BOCOR-DARI-REQUEST-GLOBAL']);

        $request = app(ToolRequestFactory::class)->make(IndexPurchaseOrderRequest::class, [], $user);

        expect($request->input('search'))->toBeNull()
            ->and($request->query->all())->toBe([]);
    });

    it('menolak kelas yang bukan FormRequest', function () {
        $user = makeAssistantUser();

        expect(fn () => app(ToolRequestFactory::class)->make(stdClass::class, [], $user))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('ReportLinkCatalog', function () {
    it('setiap izin katalog ada di routes/api/reports.php atau route lain yang terdaftar', function () {
        $sources = implode("\n", [
            file_get_contents(base_path('routes/api/reports.php')),
            file_get_contents(base_path('routes/api/general-ledger-report.php')),
            file_get_contents(base_path('routes/api/stock-monitor.php')),
            file_get_contents(base_path('routes/api/cash-flow-forecast.php')),
            file_get_contents(base_path('routes/api/subscriptions.php')),
            file_get_contents(base_path('routes/api/manufacturing.php')),
            file_get_contents(base_path('routes/api/projects.php')),
            file_get_contents(base_path('routes/api/consolidation.php')),
            file_get_contents(base_path('routes/api/intercompany.php')),
        ]);

        foreach (app(ReportLinkCatalog::class)->entries() as $entry) {
            expect($sources)->toContain("permission:{$entry['permission']}");

            foreach ($entry['also_requires'] ?? [] as $permission) {
                expect($sources)->toContain("permission:{$permission}");
            }
        }
    });

    it('setiap route katalog berbentuk path SPA aman', function () {
        foreach (app(ReportLinkCatalog::class)->entries() as $entry) {
            expect($entry['route'])->toMatch('/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/');
        }
    });

    it('menolak user tanpa izin laporan (null)', function () {
        $user = makeAssistantUser();

        expect(app(ReportLinkCatalog::class)->buildLink($user, 'trial-balance', ['fiscal_year_id' => 1]))->toBeNull();
    });

    it('menolak slug tidak dikenal', function () {
        $user = makeAssistantUser(['trial_balance_report']);

        expect(app(ReportLinkCatalog::class)->buildLink($user, 'tidak-ada', []))->toBeNull();
    });

    it('memfilter query key di luar allowlist dan meng-encode nilai', function () {
        $user = makeAssistantUser(['general_ledger_report']);

        $url = app(ReportLinkCatalog::class)->buildLink($user, 'general-ledger', [
            'account_id' => 12,
            'start_date' => '2026-01-01',
            'password' => 'rahasia',
            'search' => 'a&b=c',
        ]);

        expect($url)->toBe('/reports/general-ledger?account_id=12&start_date=2026-01-01')
            ->and($url)->not->toContain('password')
            ->and($url)->not->toContain('rahasia');
    });

    it('menghasilkan URL relatif aman yang cocok regex', function () {
        $user = makeAssistantUser(['trial_balance_report']);

        $url = app(ReportLinkCatalog::class)->buildLink($user, 'trial-balance', ['fiscal_year_id' => 3]);

        expect($url)->toBe('/reports/trial-balance?fiscal_year_id=3')
            ->and($url)->toMatch('/^\/(?!\/)[a-zA-Z0-9_\-\/?=&#]*$/');
    });
});

describe('ReportLinkTool', function () {
    it('tidak terlihat untuk user tanpa satu pun izin laporan', function () {
        $registry = new ToolRegistry;
        $registry->register(app(ReportLinkTool::class));

        expect($registry->toolsForUser(makeAssistantUser()))->toBe([]);
    });

    it('memberi tautan untuk user yang punya izin laporan terkait', function () {
        $registry = new ToolRegistry;
        $registry->register(app(ReportLinkTool::class));

        $result = $registry->invoke('report_link', makeAssistantUser(['balance_sheet_report']), [
            'slug' => 'balance-sheet',
            'filters' => ['fiscal_year_id' => 2],
        ]);

        expect($result->data)->toBe(['links' => [['slug' => 'balance-sheet', 'url' => '/reports/balance-sheet?fiscal_year_id=2']]])
            ->and($result->rowCount)->toBe(1);
    });

    it('mengembalikan daftar kosong bila user tidak berizin untuk slug yang diminta', function () {
        $registry = new ToolRegistry;
        $registry->register(app(ReportLinkTool::class));

        $result = $registry->invoke('report_link', makeAssistantUser(['balance_sheet_report']), [
            'slug' => 'cash-flow',
        ]);

        expect($result->data)->toBe(['links' => []])
            ->and($result->rowCount)->toBe(0);
    });

    it('menolak slug di luar enum schema', function () {
        $registry = new ToolRegistry;
        $registry->register(app(ReportLinkTool::class));

        expect(fn () => $registry->invoke('report_link', makeAssistantUser(['balance_sheet_report']), [
            'slug' => 'bukan-laporan',
        ]))->toThrow(ValidationException::class);
    });
});
