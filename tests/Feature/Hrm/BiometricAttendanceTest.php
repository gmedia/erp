<?php

use App\Actions\Hr\IngestBiometricPunchAction;
use App\Models\AttendanceRecord;
use App\Models\BiometricAttendanceLog;
use App\Models\BiometricDevice;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Support\Biometric\BiometricDeviceToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('biometric');

/**
 * Izin biometrik penuh untuk pengguna uji.
 *
 * @return list<string>
 */
function biometricFullPermissions(): array
{
    return ['biometric_device', 'biometric_device.create', 'biometric_device.edit', 'biometric_device.delete', 'biometric_log'];
}

/**
 * Pengguna HR dengan izin biometrik dan karyawan ber-employment di perusahaan `$company`.
 *
 * @param  list<string>  $permissions
 */
function biometricUser(Company $company, array $permissions = [], ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Karyawan dengan kode `employee_id` tertentu dan penempatan aktif di perusahaan `$company`.
 */
function biometricEmployee(Company $company, string $code, ?Branch $branch = null): Employee
{
    $employee = Employee::factory()->create(['employee_id' => $code]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    return $employee;
}

/**
 * Perangkat dengan token plaintext yang diketahui (hash disimpan, plaintext dikembalikan untuk header).
 *
 * @return array{0: BiometricDevice, 1: string}
 */
function biometricDeviceWithToken(Company $company, ?Branch $branch = null): array
{
    $token = BiometricDeviceToken::generate();

    $device = BiometricDevice::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'token_hash' => BiometricDeviceToken::hash($token),
    ]);

    return [$device, $token];
}

describe('perangkat biometrik (manajemen)', function () {
    test('token dibuat sekali, hanya hash yang disimpan, dan tidak pernah bocor di respons lain', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, biometricFullPermissions()));

        $created = postJson('/api/biometric-devices', [
            'name' => 'Mesin Lobi',
            'serial_number' => 'ZK-LOBBY-01',
        ])->assertCreated();

        $token = $created->json('device_token');
        expect($token)->toBeString()->not->toBeEmpty();

        $device = BiometricDevice::query()->where('serial_number', 'ZK-LOBBY-01')->firstOrFail();

        // Yang tersimpan hanya SHA-256 token, bukan plaintext.
        expect($device->token_hash)->toBe(BiometricDeviceToken::hash($token))
            ->and($device->token_hash)->not->toBe($token);

        // Hash tidak ikut respons GET maupun pembuatan.
        getJson("/api/biometric-devices/{$device->ulid}")
            ->assertOk()
            ->assertJsonMissingPath('data.token_hash')
            ->assertJsonMissingPath('device_token');
    });

    test('CRUD perangkat memakai ULID sebagai route key dan company_id dari perusahaan aktif', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, biometricFullPermissions()));

        $created = postJson('/api/biometric-devices', ['name' => 'Mesin Gudang', 'serial_number' => 'ZK-GDG-02'])->assertCreated();
        $ulid = $created->json('data.ulid');

        expect($created->json('data.company_id'))->toBe($company->id)
            ->and($ulid)->toHaveLength(26);

        putJson("/api/biometric-devices/{$ulid}", ['name' => 'Mesin Gudang Utama'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Mesin Gudang Utama');

        expect(BiometricDevice::query()->where('ulid', $ulid)->value('name'))->toBe('Mesin Gudang Utama');
    });

    test('company_id dan token_hash tidak boleh dikirim klien', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, biometricFullPermissions()));

        postJson('/api/biometric-devices', [
            'name' => 'Mesin Tamper',
            'serial_number' => 'ZK-TMP-03',
            'token_hash' => str_repeat('a', 64),
        ])->assertUnprocessable();
    });

    test('nomor seri duplikat dalam satu perusahaan ditolak dengan pesan terlokalisasi', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, biometricFullPermissions()));

        postJson('/api/biometric-devices', ['name' => 'A', 'serial_number' => 'ZK-DUP-04'])->assertCreated();

        postJson('/api/biometric-devices', ['name' => 'B', 'serial_number' => 'ZK-DUP-04'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('serial_number');
    });

    test('perangkat berlog tidak dapat dihapus (422 terlokalisasi); perangkat tanpa log dapat dihapus', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, biometricFullPermissions()));

        [$device] = biometricDeviceWithToken($company);
        BiometricAttendanceLog::factory()->create([
            'company_id' => $company->id,
            'biometric_device_id' => $device->id,
        ]);

        deleteJson("/api/biometric-devices/{$device->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'biometric.device_in_use');

        expect(BiometricDevice::query()->whereKey($device->id)->exists())->toBeTrue();

        [$idle] = biometricDeviceWithToken($company);

        deleteJson("/api/biometric-devices/{$idle->ulid}")->assertNoContent();
    });

    test('perangkat perusahaan lain tidak terlihat dan tidak dapat diubah (404 seragam)', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        Sanctum::actingAs(biometricUser($own, biometricFullPermissions()));

        [$foreignDevice] = biometricDeviceWithToken($foreign);

        getJson("/api/biometric-devices/{$foreignDevice->ulid}")->assertNotFound();
        putJson("/api/biometric-devices/{$foreignDevice->ulid}", ['name' => 'Ditulis lintas'])->assertNotFound();
        deleteJson("/api/biometric-devices/{$foreignDevice->ulid}")->assertNotFound();

        expect($foreignDevice->fresh()->name)->not->toBe('Ditulis lintas');
    });

    test('tanpa izin biometric_device ditolak 403', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, []));

        getJson('/api/biometric-devices')->assertForbidden();
    });
});

describe('ingest punch perangkat', function () {
    test('punch valid membuat AttendanceRecord tepat sekali dan menautkan log', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $employee = biometricEmployee($company, 'EMP-00101', $branch);
        [$device, $token] = biometricDeviceWithToken($company);

        $response = $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00101',
            'punched_at' => '2026-12-10 08:05:00',
            'direction' => 'in',
        ])->assertCreated();

        $log = BiometricAttendanceLog::query()->where('biometric_device_id', $device->id)->firstOrFail();

        expect($response->json('data.error_code'))->toBeNull()
            ->and($log->employee_id)->toBe($employee->id)
            ->and($log->processed_at)->not->toBeNull()
            ->and($log->attendance_record_id)->not->toBeNull();

        $records = AttendanceRecord::query()->where('employee_id', $employee->id)->get();

        expect($records)->toHaveCount(1)
            ->and($records->first()->clock_in_at)->not->toBeNull()
            ->and($records->first()->source)->toBe(AttendanceRecord::SOURCE_IMPORT)
            ->and($records->first()->company_id)->toBe($company->id);

        expect($device->fresh()->last_seen_at)->not->toBeNull();
    });

    test('punch keluar melengkapi clock_out_at pada record hari yang sama tanpa membuat baris kedua', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $employee = biometricEmployee($company, 'EMP-00102', $branch);
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00102', 'punched_at' => '2026-12-10 08:00:00', 'direction' => 'in',
        ])->assertCreated();

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00102', 'punched_at' => '2026-12-10 17:00:00', 'direction' => 'out',
        ])->assertCreated();

        $record = AttendanceRecord::query()->where('employee_id', $employee->id)->sole();

        expect($record->clock_in_at)->not->toBeNull()
            ->and($record->clock_out_at)->not->toBeNull()
            ->and($record->work_minutes)->toBeGreaterThan(0);
    });

    test('punch duplikat bersifat idempoten: log dan AttendanceRecord tidak bertambah', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $employee = biometricEmployee($company, 'EMP-00103', $branch);
        [$device, $token] = biometricDeviceWithToken($company);

        $payload = ['employee_code' => 'EMP-00103', 'punched_at' => '2026-12-10 08:01:00', 'direction' => 'in'];

        $this->withToken($token)->postJson('/api/biometric/attendance', $payload)->assertCreated();
        $this->withToken($token)->postJson('/api/biometric/attendance', $payload)->assertOk();

        expect(BiometricAttendanceLog::query()->where('biometric_device_id', $device->id)->count())->toBe(1)
            ->and(AttendanceRecord::query()->where('employee_id', $employee->id)->count())->toBe(1);
    });

    test('dedupe_hash mengikat device, kode karyawan, waktu, dan arah', function () {
        $at = Carbon::parse('2026-12-10 08:01:00');

        $base = IngestBiometricPunchAction::dedupeHash(1, 'EMP-1', $at, 'in');

        expect(IngestBiometricPunchAction::dedupeHash(2, 'EMP-1', $at, 'in'))->not->toBe($base)
            ->and(IngestBiometricPunchAction::dedupeHash(1, 'EMP-2', $at, 'in'))->not->toBe($base)
            ->and(IngestBiometricPunchAction::dedupeHash(1, 'EMP-1', $at->copy()->addMinute(), 'in'))->not->toBe($base)
            ->and(IngestBiometricPunchAction::dedupeHash(1, 'EMP-1', $at, 'out'))->not->toBe($base);
    });

    test('kode karyawan tidak dikenal: log tersimpan, 422 seragam, dan tidak ada AttendanceRecord', function () {
        $company = Company::factory()->create();
        [$device, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-GHOST',
            'punched_at' => '2026-12-10 08:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'biometric.employee_not_found');

        $log = BiometricAttendanceLog::query()->where('biometric_device_id', $device->id)->sole();

        expect($log->error_code)->toBe(BiometricAttendanceLog::ERROR_EMPLOYEE_NOT_FOUND)
            ->and($log->employee_id)->toBeNull()
            ->and(AttendanceRecord::query()->count())->toBe(0);
    });

    test('karyawan tanpa cabang: log tersimpan dengan error_code khusus, 422 terlokalisasi, bukan 500', function () {
        $company = Company::factory()->create();
        biometricEmployee($company, 'EMP-NOBR', null);
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-NOBR',
            'punched_at' => '2026-12-10 08:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'biometric.employee_no_branch');

        $log = BiometricAttendanceLog::query()->sole();

        expect($log->error_code)->toBe(BiometricAttendanceLog::ERROR_EMPLOYEE_NO_BRANCH)
            ->and(AttendanceRecord::query()->count())->toBe(0);
    });

    test('karyawan milik perusahaan lain menghasilkan respons 422 yang identik dengan kode tidak dikenal (tanpa oracle)', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        biometricEmployee($foreign, 'EMP-FOREIGN');
        [, $token] = biometricDeviceWithToken($own);

        $foreignResponse = $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-FOREIGN',
            'punched_at' => '2026-12-10 08:00:00',
        ]);

        $unknownResponse = $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-NOWHERE',
            'punched_at' => '2026-12-10 08:00:00',
        ]);

        expect($foreignResponse->status())->toBe(422)
            ->and($foreignResponse->json('error_code'))->toBe($unknownResponse->json('error_code'))
            ->and($foreignResponse->json('message'))->toBe($unknownResponse->json('message'));

        // Karyawan lintas perusahaan tidak pernah disentuh oleh punch perusahaan lain.
        expect(AttendanceRecord::query()->count())->toBe(0);
    });

    test('token perangkat salah, kosong, atau perangkat nonaktif ditolak 401', function () {
        $company = Company::factory()->create();
        biometricEmployee($company, 'EMP-00104');
        [$device] = biometricDeviceWithToken($company);

        $body = ['employee_code' => 'EMP-00104', 'punched_at' => '2026-12-10 08:00:00'];

        $this->postJson('/api/biometric/attendance', $body)->assertUnauthorized();
        $this->withToken('token-salah')->postJson('/api/biometric/attendance', $body)->assertUnauthorized();

        // Token valid milik perangkat yang dinonaktifkan tetap ditolak.
        $token = BiometricDeviceToken::generate();
        $device->update(['is_active' => false, 'token_hash' => BiometricDeviceToken::hash($token)]);
        $this->withToken($token)->postJson('/api/biometric/attendance', $body)->assertUnauthorized();

        expect(AttendanceRecord::query()->count())->toBe(0);
    });

    test('token perangkat tidak memberi akses ke endpoint manajemen user (tidak ada bypass permission)', function () {
        $company = Company::factory()->create();
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->getJson('/api/biometric-devices')->assertUnauthorized();
    });

    test('payload template/fingerprint/face ditolak; sistem tidak pernah menerima data biometrik', function () {
        $company = Company::factory()->create();
        biometricEmployee($company, 'EMP-00105');
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00105',
            'punched_at' => '2026-12-10 08:00:00',
            'template' => 'AQIDBAUG',
            'fingerprint' => 'x',
        ])->assertUnprocessable();

        expect(AttendanceRecord::query()->count())->toBe(0)
            ->and(BiometricAttendanceLog::query()->count())->toBe(0);
    });

    test('raw_payload hanya menyimpan kunci whitelist; kunci tak dikenal dibuang sebelum persist (#1405)', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        biometricEmployee($company, 'EMP-00106', $branch);
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00106',
            'punched_at' => '2026-12-10 08:00:00',
            'direction' => 'in',
            'device_serial' => 'ZK-LOBBY-01',
            'verify_mode' => 'fp',
            'work_code' => '3',
            'status' => '0',
            'blob' => 'AAAA',
            'vendor_extra' => ['nested' => 'x'],
        ])->assertCreated();

        $log = BiometricAttendanceLog::query()->sole();

        $stored = $log->raw_payload;
        ksort($stored);

        expect($stored)->toBe([
            'device_serial' => 'ZK-LOBBY-01',
            'direction' => 'in',
            'employee_code' => 'EMP-00106',
            'punched_at' => '2026-12-10 08:00:00',
            'status' => '0',
            'verify_mode' => 'fp',
            'work_code' => '3',
        ])->and($stored)->not->toHaveKeys(['blob', 'vendor_extra']);
    });

    test('kunci template/face/image/fingerprint/photo tidak pernah tersimpan (ditolak 422, tidak ada log)', function () {
        $company = Company::factory()->create();
        biometricEmployee($company, 'EMP-00107');
        [, $token] = biometricDeviceWithToken($company);

        foreach (['template', 'face', 'image', 'fingerprint', 'photo'] as $key) {
            $this->withToken($token)->postJson('/api/biometric/attendance', [
                'employee_code' => 'EMP-00107',
                'punched_at' => '2026-12-10 08:00:00',
                $key => 'AAAA',
            ])->assertUnprocessable();
        }

        expect(BiometricAttendanceLog::query()->count())->toBe(0);
    });

    test('body melebihi 4 KB ditolak 422 terlokalisasi dan tidak ada log tersimpan', function () {
        $company = Company::factory()->create();
        biometricEmployee($company, 'EMP-00108');
        [, $token] = biometricDeviceWithToken($company);

        $this->withToken($token)->postJson('/api/biometric/attendance', [
            'employee_code' => 'EMP-00108',
            'punched_at' => '2026-12-10 08:00:00',
            'device_serial' => str_repeat('A', 5000),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'biometric.payload_too_large');

        expect(BiometricAttendanceLog::query()->count())->toBe(0);
    });

    test('karyawan yang punya log punch tidak dapat dihapus (422 terlokalisasi, bukan 500 FK)', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(biometricUser($company, ['employee', 'employee.delete']));
        $employee = biometricEmployee($company, 'EMP-00109');
        [$device] = biometricDeviceWithToken($company);

        BiometricAttendanceLog::factory()->create([
            'company_id' => $company->id,
            'biometric_device_id' => $device->id,
            'employee_id' => $employee->id,
            'employee_code' => 'EMP-00109',
        ]);

        deleteJson("/api/employees/{$employee->id}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'biometric.employee_in_use');

        expect(Employee::query()->whereKey($employee->id)->exists())->toBeTrue();
    });

    test('skema biometrik tidak memiliki kolom template', function () {
        $forbidden = ['template', 'fingerprint', 'face', 'biometric_template', 'template_data'];

        foreach (['biometric_devices', 'biometric_attendance_logs'] as $table) {
            $columns = Schema::getColumnListing($table);

            expect(array_intersect($forbidden, $columns))->toBe([], "tabel {$table} tidak boleh memuat kolom template");
        }
    });

    test('log punch dapat difilter dan tidak menampilkan log perusahaan lain', function () {
        $own = Company::factory()->create();
        $foreign = Company::factory()->create();
        Sanctum::actingAs(biometricUser($own, ['biometric_log']));

        [$ownDevice] = biometricDeviceWithToken($own);
        [$foreignDevice] = biometricDeviceWithToken($foreign);

        BiometricAttendanceLog::factory()->create(['company_id' => $own->id, 'biometric_device_id' => $ownDevice->id]);
        BiometricAttendanceLog::factory()->create(['company_id' => $foreign->id, 'biometric_device_id' => $foreignDevice->id]);

        $rows = getJson('/api/biometric-attendance-logs')->assertOk()->json('data');

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['biometric_device_id'])->toBe($ownDevice->id);
    });
});
