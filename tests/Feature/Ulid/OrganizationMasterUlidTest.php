<?php

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\Position;
use App\Models\User;
use App\Support\Database\NotificationTargetUrlUlidMigrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

/**
 * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
 */
function organizationUlidCases(): array
{
    return [
        'branches' => [Branch::class, 'branches', 'branches', 'branch'],
        'departments' => [Department::class, 'departments', 'departments', 'department'],
        'positions' => [Position::class, 'positions', 'positions', 'position'],
        'employees' => [Employee::class, 'employees', 'employees', 'employee'],
    ];
}

function organizationUlidActor(string $permission): User
{
    $user = createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @return array<string, mixed>
 */
function organizationUlidUpdatePayload(string $model): array
{
    return $model === Employee::class ? ['name' => 'Nama Diperbarui', 'phone' => '081234567890'] : ['name' => 'Nama Diperbarui'];
}

foreach (organizationUlidCases() as $label => [$model, $table, $path, $permission]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = $model::factory()->create();

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show update destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission) {
            organizationUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            putJson("/api/{$path}/{$record->ulid}", organizationUlidUpdatePayload($model))
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid)
                ->assertJsonPath('data.name', 'Nama Diperbarui');

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();

            expect($model::query()->whereKey($record->id)->exists())->toBeFalse();
        });

        test('update lewat ulid mengabaikan PK sendiri pada aturan unique tetapi menolak duplikat', function () use ($model, $path, $permission) {
            organizationUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            putJson("/api/{$path}/{$record->ulid}", ['name' => $record->name])->assertOk();

            if ($model === Employee::class) {
                putJson("/api/{$path}/{$record->ulid}", ['employee_id' => $other->employee_id])->assertUnprocessable();
                putJson("/api/{$path}/{$record->ulid}", ['employee_id' => $record->employee_id, 'email' => $record->email])->assertOk();

                return;
            }

            putJson("/api/{$path}/{$record->ulid}", ['name' => $other->name])->assertUnprocessable();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            organizationUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            organizationUlidActor($permission);
            $record = $model::factory()->create();

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('index memuat ulid dan lookup ?id= mengembalikan baris tepat tanpa path numerik', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            organizationUlidActor($permission);
            $record = $model::factory()->create();
            $other = $model::factory()->create();

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);

            $ids = collect(getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk()->json('data'))->pluck('id');

            expect($ids->all())->toBe([$record->id])
                ->and($ids->contains($other->id))->toBeFalse();
        });

        test('user tanpa permission ditolak 403 pada index dan show ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = $model::factory()->create();

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });
    });
}

describe('ULID publik branches: pembuatan', function () {
    test('store cabang mengembalikan ulid yang bisa dipakai untuk show', function () {
        organizationUlidActor('branch');

        $ulid = postJson('/api/branches', ['name' => 'Cabang Bandung'])
            ->assertCreated()
            ->json('data.ulid');

        expect($ulid)->toBeString()->toHaveLength(26);
        getJson("/api/branches/{$ulid}")->assertOk()->assertJsonPath('data.name', 'Cabang Bandung');
    });
});

describe('ULID publik employees: sub-route', function () {
    test('permissions dan user employee menerima ulid serta menolak id numerik saat fallback nonaktif', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['employee', 'employee.edit', 'user', 'user.edit', 'branch']), ['*']);

        $employee = Employee::factory()->create(['user_id' => null]);
        $permission = Permission::firstOrCreate(['name' => 'branch'], ['display_name' => 'Branch']);

        config(['ulid.numeric_route_fallback' => false]);

        getJson("/api/employees/{$employee->ulid}/permissions")->assertOk()->assertJson([]);
        getJson("/api/employees/{$employee->id}/permissions")->assertNotFound();

        postJson("/api/employees/{$employee->ulid}/permissions", ['permissions' => [$permission->id]])->assertOk();
        expect($employee->permissions()->pluck('permissions.id')->all())->toBe([$permission->id]);

        getJson("/api/employees/{$employee->ulid}/user")
            ->assertOk()
            ->assertJsonPath('user', null)
            ->assertJsonPath('employee.name', $employee->name);
        getJson("/api/employees/{$employee->id}/user")->assertNotFound();

        $response = postJson("/api/employees/{$employee->ulid}/user", [
            'name' => 'Budi Santoso',
            'email' => 'budi.santoso@perusahaan.contoh',
            'password' => 'rahasia-panjang-123',
        ])->assertOk();

        $user = User::query()->where('email', 'budi.santoso@perusahaan.contoh')->firstOrFail();

        expect($response->json('user.ulid'))->toBe($user->ulid)
            ->and($response->json('user.id'))->toBe($user->id)
            ->and($employee->refresh()->user_id)->toBe($user->id);

        getJson("/api/employees/{$employee->ulid}/user")->assertOk()->assertJsonPath('user.ulid', $user->ulid);
    });

    test('store karyawan mengembalikan ulid dan resource memuat ulid relasi user', function () {
        organizationUlidActor('employee');
        $employee = Employee::factory()->create();

        getJson("/api/employees/{$employee->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $employee->ulid)
            ->assertJsonStructure(['data' => ['id', 'ulid', 'employee_id', 'name', 'email']]);
    });
});

describe('ULID publik users', function () {
    test('kolom ulid users NOT NULL + UNIQUE dan route key adalah ulid', function () {
        $column = collect(Schema::getColumns('users'))->firstWhere('name', 'ulid');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeFalse()
            ->and(Schema::hasIndex('users', ['ulid'], 'unique'))->toBeTrue();

        $user = User::factory()->create();

        expect($user->ulid)->toBeString()->toHaveLength(26)
            ->and($user->ulid)->toBe(strtolower($user->ulid))
            ->and($user->getRouteKeyName())->toBe('ulid');
    });

    test('apiIndex apiShow dan apiTable memuat id + ulid dan apiShow menerima ulid', function () {
        config(['ulid.numeric_route_fallback' => false]);
        Sanctum::actingAs(createTestUserWithPermissions(['user']), ['*']);
        $target = User::factory()->create(['name' => 'Siti Rahayu', 'email' => 'siti.rahayu@perusahaan.contoh']);
        $employee = Employee::factory()->create(['user_id' => $target->id]);

        getJson("/api/users?id={$target->id}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('data.0.ulid', $target->ulid);

        getJson("/api/users/{$target->ulid}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.ulid', $target->ulid);

        getJson("/api/users/{$target->id}")->assertNotFound();

        $table = getJson('/api/users/table?search=Siti&per_page=15')->assertOk();

        expect($table->json('data.0.ulid'))->toBe($target->ulid)
            ->and($table->json('data.0.employee.ulid'))->toBe($employee->ulid)
            ->and($table->json('data.0.employee.id'))->toBe($employee->id);
    });

    test('user tanpa permission ditolak 403 pada users dan show ulid', function () {
        Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
        $target = User::factory()->create();

        getJson('/api/users')->assertForbidden();
        getJson("/api/users/{$target->ulid}")->assertForbidden();
    });
});

test('NotificationTargetUrlUlidMigrator mengonversi url master organisasi ke ulid', function () {
    $cases = [
        ['/branches', Branch::factory()->create()],
        ['/departments', Department::factory()->create()],
        ['/positions', Position::factory()->create()],
        ['/employees', Employee::factory()->create()],
        ['/users', User::factory()->create()],
    ];

    foreach ($cases as [$prefix, $record]) {
        $notificationId = (string) Str::uuid();

        DB::table('notifications')->insert([
            'id' => $notificationId,
            'type' => 'App\\Notifications\\GenericAppNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => 1,
            'data' => json_encode(['target_url' => "{$prefix}/{$record->id}"], JSON_UNESCAPED_SLASHES),
            'dedupe_key' => 'ulid-organization-' . $notificationId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(NotificationTargetUrlUlidMigrator::migrate())->toBe(5);

    $urls = DB::table('notifications')->pluck('data')->map(fn ($d) => json_decode($d, true)['target_url'])->all();

    foreach ($cases as [$prefix, $record]) {
        expect($urls)->toContain("{$prefix}/{$record->ulid}");
    }
});
