<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Http\Resources\Tax\CoretaxExportBatchResource;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\ChunkedUpload;
use App\Models\CoretaxExportBatch;
use App\Models\Setting;
use App\Models\User;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use App\Support\Uploads\SafeSvgValidator;
use Database\Seeders\AuthenticationSettingSeeder;
use Database\Seeders\SettingSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('security');

beforeEach(function (): void {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');
});

const SEC_SVG_NS = 'xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"';

function secCleanSvg(): string
{
    return '<svg ' . SEC_SVG_NS . '><rect width="10" height="10" fill="#f97316"/></svg>';
}

/**
 * @return array<string, string>
 */
function secMaliciousSvgs(): array
{
    return [
        'script' => '<svg ' . SEC_SVG_NS . '><script>alert(1)</script></svg>',
        'onload' => '<svg ' . SEC_SVG_NS . ' onload="alert(1)"><rect width="1" height="1"/></svg>',
        'entity-encoded data uri' => '<svg ' . SEC_SVG_NS . ' xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<image xlink:href="&#100;ata:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="/></svg>',
        'entity-encoded javascript' => '<svg ' . SEC_SVG_NS . '><a href="&#106;avascript:alert(1)"><rect width="1" height="1"/></a></svg>',
        'foreignObject' => '<svg ' . SEC_SVG_NS . '><foreignObject><div>x</div></foreignObject></svg>',
        'style url' => '<svg ' . SEC_SVG_NS . '><rect style="fill:url(http://evil.example/x)" width="1" height="1"/></svg>',
        'external href' => '<svg ' . SEC_SVG_NS . '><use href="https://evil.example/x.svg#a"/></svg>',
        'malformed' => '<svg ' . SEC_SVG_NS . '><rect></svg>',
        'xml-stylesheet xslt' => '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="#x"?>'
            . '<svg ' . SEC_SVG_NS . '><xsl:stylesheet id="x" version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">'
            . '<xsl:template match="/"><script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script></xsl:template>'
            . '</xsl:stylesheet><rect width="1" height="1"/></svg>',
        'xml-stylesheet css' => '<?xml-stylesheet type="text/css" href="https://example.com/x.css"?>'
            . '<svg ' . SEC_SVG_NS . '><rect width="1" height="1"/></svg>',
        'xhtml namespace element' => '<svg ' . SEC_SVG_NS . '><div xmlns="http://www.w3.org/1999/xhtml">x</div></svg>',
        'css escaped @import' => '<svg ' . SEC_SVG_NS . '><style>@\\69 mport "https://example.com/x.css";</style><rect width="1" height="1"/></svg>',
        'css escaped url in style element' => '<svg ' . SEC_SVG_NS . '><style>rect { fill: \\75 rl(https://example.com/x) }</style><rect width="1" height="1"/></svg>',
        'css escaped url in style attribute' => '<svg ' . SEC_SVG_NS . '><rect style="fill:\\75 rl(https://example.com/x)" width="1" height="1"/></svg>',
        'css comment split url' => '<svg ' . SEC_SVG_NS . '><style>rect { fill: u/**/rl(https://example.com/x) }</style><rect width="1" height="1"/></svg>',
    ];
}

function secJpegBytes(): string
{
    $image = imagecreatetruecolor(8, 8);
    ob_start();
    imagejpeg($image);
    imagedestroy($image);

    return (string) ob_get_clean();
}

/**
 * Mengunggah isi berkas utuh (satu potongan) lalu menyelesaikannya.
 */
function secUploadWhole(string $purpose, string $name, string $content): TestResponse
{
    $created = postJson('/api/uploads', [
        'purpose' => $purpose,
        'file_name' => $name,
        'file_size' => strlen($content),
    ])->assertCreated()->json('data');

    putJson("/api/uploads/{$created['upload_id']}/chunks/0", [
        'chunk' => UploadedFile::fake()->createWithContent('chunk-0', $content),
    ])->assertOk();

    return postJson("/api/uploads/{$created['upload_id']}/complete");
}

function secAdminSettingsUser(): User
{
    $user = createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

describe('chunked upload extension allowlist (CWE-434)', function (): void {
    beforeEach(function (): void {
        Sanctum::actingAs(User::factory()->create());
    });

    it('menolak ekstensi di luar allowlist purpose saat init', function (string $name): void {
        postJson('/api/uploads', ['purpose' => 'leave_attachment', 'file_name' => $name, 'file_size' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file_name']);

        expect(ChunkedUpload::query()->count())->toBe(0);
    })->with(['evil.html', 'shell.php', 'xss.svg', 'tanpa-ekstensi', 'ganda.pdf.php', 'EVIL.HTML']);

    it('menerima ekstensi allowlist tanpa peduli huruf besar', function (): void {
        postJson('/api/uploads', ['purpose' => 'leave_attachment', 'file_name' => 'Surat.PDF', 'file_size' => 100])
            ->assertCreated();
    });

    it('menolak polyglot JPEG berekstensi .html saat complete walau lolos init', function (): void {
        $jpeg = secJpegBytes();
        $created = postJson('/api/uploads', [
            'purpose' => 'leave_attachment', 'file_name' => 'foto.jpg', 'file_size' => strlen($jpeg),
        ])->assertCreated()->json('data');

        // Simulasi token lama/ditanam: nama asli diganti ekstensi aktif setelah init.
        ChunkedUpload::query()->whereKey($created['upload_id'])->update(['original_name' => 'evil.html']);

        putJson("/api/uploads/{$created['upload_id']}/chunks/0", [
            'chunk' => UploadedFile::fake()->createWithContent('chunk-0', $jpeg),
        ])->assertOk();

        postJson("/api/uploads/{$created['upload_id']}/complete")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload']);

        expect(ChunkedUpload::query()->find($created['upload_id'])->status)->not->toBe(ChunkedUpload::STATUS_COMPLETED);
    });

    it('tetap menyelesaikan JPEG sah dengan ekstensi .jpg', function (): void {
        secUploadWhole('leave_attachment', 'foto.jpg', secJpegBytes())
            ->assertOk()
            ->assertJsonPath('data.mime_type', 'image/jpeg');
    });

    it('menurunkan ekstensi promote dari allowlist, bukan dari nama asli mentah', function (): void {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'leave_attachment', 'evil.html', 'image/jpeg', secJpegBytes());

        $path = app(PromoteChunkedUploadAction::class)->execute($upload->id, 'leave_attachment');

        expect($path)->toEndWith('.bin')->not->toContain('.html');

        $good = completedChunkedUpload($user, 'leave_attachment', 'Foto.JPG', 'image/jpeg', secJpegBytes());
        $goodPath = app(PromoteChunkedUploadAction::class)->execute($good->id, 'leave_attachment');

        expect($goodPath)->toEndWith('.jpg');
    });

    it('menolak purpose test di environment produksi', function (): void {
        postJson('/api/uploads', ['purpose' => 'test', 'file_name' => 'a.txt', 'file_size' => 5])->assertCreated();

        app()->detectEnvironment(fn (): string => 'production');

        postJson('/api/uploads', ['purpose' => 'test', 'file_name' => 'a.txt', 'file_size' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['purpose']);
    });
});

describe('SafeSvgValidator dan penerapannya (CWE-79)', function (): void {
    it('menolak SVG berbahaya dan menerima SVG bersih pada validator', function (string $label, string $svg): void {
        expect(SafeSvgValidator::isSafe($svg))->toBeFalse("{$label} seharusnya ditolak");
    })->with(fn (): array => array_map(fn (string $svg, string $label): array => [$label, $svg], secMaliciousSvgs(), array_keys(secMaliciousSvgs())));

    it('menerima SVG bersih', function (): void {
        expect(SafeSvgValidator::isSafe(secCleanSvg()))->toBeTrue();
    });

    it('menolak SVG UTF-16BE dengan DOCTYPE/ENTITY internal (Stored XSS)', function (): void {
        $svg = '<!DOCTYPE svg [<!ENTITY x "<script>alert(1)</script>">]><svg ' . SEC_SVG_NS . '>&x;</svg>';
        $utf16 = "\xFE\xFF" . mb_convert_encoding($svg, 'UTF-16BE', 'UTF-8');

        expect(SafeSvgValidator::isSafe($utf16))->toBeFalse()
            ->and(SafeSvgValidator::violation($utf16))->toBe('malformed');
    });

    it('menolak SVG dengan NUL byte atau non-UTF-8', function (string $contents): void {
        expect(SafeSvgValidator::isSafe($contents))->toBeFalse();
    })->with([
        'nul byte' => ['<svg ' . SEC_SVG_NS . "><rect/>\0</svg>"],
        'invalid utf-8' => ['<svg ' . SEC_SVG_NS . "><rect id=\"\xFF\"/></svg>"],
    ]);

    it('menolak bypass penghapus komentar CSS via string "/*"', function (): void {
        $svg = '<svg ' . SEC_SVG_NS . '><style>.a{content:"/*"} rect{fill:url(https://example.com/x)} .b{content:"*/"}</style>'
            . '<rect class="a" width="1" height="1"/></svg>';

        expect(SafeSvgValidator::isSafe($svg))->toBeFalse();
    });

    it('menolak escape backslash CSS pada atribut presentasi', function (string $attribute): void {
        $svg = '<svg ' . SEC_SVG_NS . '><rect ' . $attribute . '="\\75 rl(https://example.com/x)" width="1" height="1"/></svg>';

        expect(SafeSvgValidator::isSafe($svg))->toBeFalse();
    })->with(['fill', 'filter', 'mask', 'cursor', 'clip-path', 'marker-start', 'marker-mid', 'marker-end']);

    it('menerima SVG bersih dengan deklarasi XML dan style lokal', function (): void {
        $svg = '<?xml version="1.0" encoding="UTF-8"?><svg ' . SEC_SVG_NS . ' xmlns:xlink="http://www.w3.org/1999/xlink">'
            . '<style>.a { fill: #f97316; }</style><rect class="a" width="10" height="10"/></svg>';

        expect(SafeSvgValidator::isSafe($svg))->toBeTrue();
    });

    it('menolak SVG berbahaya pada company_logo_svg dan menerima yang bersih', function (string $label, string $svg): void {
        secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);

        putJson('/api/admin-settings', ['company_logo_svg' => $svg])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['company_logo_svg']);
    })->with(fn (): array => array_map(fn (string $svg, string $label): array => [$label, $svg], secMaliciousSvgs(), array_keys(secMaliciousSvgs())));

    it('menerima company_logo_svg yang bersih', function (): void {
        secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);

        putJson('/api/admin-settings', ['company_logo_svg' => secCleanSvg()])->assertOk();
    });

    it('menolak SVG berbahaya pada token company_logo (admin-settings)', function (string $label, string $svg): void {
        $user = secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);
        $upload = completedChunkedUpload($user, 'company_logo', 'logo.svg', 'image/svg+xml', $svg);

        putJson('/api/admin-settings', ['logo_upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo_upload_id']);
    })->with(fn (): array => array_map(fn (string $svg, string $label): array => [$label, $svg], secMaliciousSvgs(), array_keys(secMaliciousSvgs())));

    it('menerima token company_logo SVG yang bersih', function (): void {
        $user = secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);
        $upload = completedChunkedUpload($user, 'company_logo', 'logo.svg', 'image/svg+xml', secCleanSvg());

        putJson('/api/admin-settings', ['logo_upload_id' => $upload->id])->assertOk();
    });

    it('menolak SVG berbahaya pada token company_entity_logo', function (string $label, string $svg): void {
        $user = createTestUserWithPermissions(['company', 'company.create', 'view_all_companies']);
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.svg', 'image/svg+xml', $svg);

        postJson('/api/companies', ['code' => 'ENT-SEC1', 'name' => 'PT Entitas Contoh', 'logo_upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo_upload_id']);
    })->with(fn (): array => array_map(fn (string $svg, string $label): array => [$label, $svg], secMaliciousSvgs(), array_keys(secMaliciousSvgs())));

    it('menerima token company_entity_logo SVG yang bersih', function (): void {
        $user = createTestUserWithPermissions(['company', 'company.create', 'view_all_companies']);
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.svg', 'image/svg+xml', secCleanSvg());

        postJson('/api/companies', ['code' => 'ENT-SEC2', 'name' => 'PT Entitas Contoh', 'logo_upload_id' => $upload->id])
            ->assertCreated();
    });

    it('menolak SVG berbahaya pada company_favicon', function (string $label, string $svg): void {
        $user = secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.svg', 'image/svg+xml', $svg);

        postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['favicon_upload_id']);
    })->with(fn (): array => array_map(fn (string $svg, string $label): array => [$label, $svg], secMaliciousSvgs(), array_keys(secMaliciousSvgs())));

    it('menerima company_favicon SVG yang bersih', function (): void {
        $user = secAdminSettingsUser();
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.svg', 'image/svg+xml', secCleanSvg());

        postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])->assertOk();
    });

    it('menolak SVG berbahaya saat complete chunk upload (company_logo, entity, favicon)', function (string $purpose): void {
        Sanctum::actingAs(User::factory()->create());

        foreach (secMaliciousSvgs() as $svg) {
            secUploadWhole($purpose, 'logo.svg', $svg)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['upload']);
        }

        secUploadWhole($purpose, 'logo.svg', secCleanSvg())->assertOk();
    })->with(['company_logo', 'company_entity_logo', 'company_favicon']);
});

describe('CoreTax private storage (CWE-552)', function (): void {
    it('menulis berkas ke disk privat local (bukan public) dan tidak mengekspos storage_path', function (): void {
        config()->set('filesystems.export_disk', 'public');
        Storage::fake('local');
        Storage::fake('public');

        expect(ExportStorage::privateDiskName())->toBe('local');

        $batch = CoretaxExportBatch::factory()->simulation()->create(['storage_disk' => 'public']);

        (new GenerateCoretaxExportBatchJob($batch->id))->handle(
            app(CoretaxBatchDatasetResolver::class),
            app(CoretaxXmlExporter::class),
            app(CoretaxCsvExporter::class),
        );

        $batch->refresh();

        expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
            ->and($batch->storage_disk)->toBe('local')
            ->and($batch->storage_path)->not->toBeNull();

        Storage::disk('local')->assertExists($batch->storage_path);
        Storage::disk('public')->assertMissing($batch->storage_path);

        $payload = (new CoretaxExportBatchResource($batch))->toArray(request());

        expect($payload)->not->toHaveKey('storage_path')
            ->and($payload)->not->toHaveKey('storage_disk')
            ->and($payload['has_file'])->toBeTrue();
    });

    it('memakai disk ekspor non-public apa adanya', function (): void {
        config()->set('filesystems.export_disk', 's3');

        expect(ExportStorage::privateDiskName())->toBe('s3');
    });
});

describe('SMTP password masking (CWE-200/522)', function (): void {
    beforeEach(function (): void {
        $this->seed(SettingSampleDataSeeder::class);
        $this->seed(AuthenticationSettingSeeder::class);
        secAdminSettingsUser();
        Setting::set('mail_password', 'smtp-rahasia-WXYZ');
    });

    it('tidak pernah mengembalikan mail_password sebagai plaintext', function (): void {
        $response = getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.smtp.mail_password', ['is_set' => true, 'last4' => 'WXYZ']);

        expect($response->getContent())->not->toContain('smtp-rahasia');
    });

    it('tidak menampilkan last4 untuk password SMTP pendek (< 8 karakter)', function (): void {
        Setting::set('mail_password', 'abc1234');

        getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.smtp.mail_password', ['is_set' => true, 'last4' => null]);
    });

    it('menyimpan password SMTP lama saat update setting lain atau mail_password kosong', function (): void {
        putJson('/api/admin-settings', ['company_name' => 'PT Contoh Sejahtera'])->assertOk();
        expect(Setting::get('mail_password'))->toBe('smtp-rahasia-WXYZ');

        putJson('/api/admin-settings', ['mail_host' => 'smtp.example.com', 'mail_password' => '', 'mail_password_clear' => '0'])->assertOk();
        expect(Setting::get('mail_password'))->toBe('smtp-rahasia-WXYZ')
            ->and(Setting::get('mail_host'))->toBe('smtp.example.com');
    });

    it('mengganti password saat diisi dan menghapusnya hanya lewat clear eksplisit', function (): void {
        putJson('/api/admin-settings', ['mail_password' => 'password-baru-9876'])->assertOk();
        expect(Setting::get('mail_password'))->toBe('password-baru-9876');

        putJson('/api/admin-settings', ['mail_password_clear' => true])->assertOk();
        expect((string) Setting::get('mail_password'))->toBe('');

        getJson('/api/admin-settings')->assertJsonPath('settings.smtp.mail_password', ['is_set' => false, 'last4' => null]);
    });
});

describe('XLSX ZIP bomb guard (CWE-409)', function (): void {
    beforeEach(function (): void {
        $this->user = createTestUserWithPermissions(['employee', 'employee.create']);
        Sanctum::actingAs($this->user, ['*']);
    });

    /**
     * @param  array<string, string>  $entries
     */
    function secZipBytes(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zipbomb');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    it('menolak XLSX dengan rasio kompresi abnormal', function (): void {
        $bytes = secZipBytes(['xl/worksheets/sheet1.xml' => str_repeat('0', 8 * 1024 * 1024)]);
        $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.xlsx', 'application/zip', $bytes);

        postJson('/api/employees/import', ['upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload_id']);
    });

    it('menolak XLSX dengan terlalu banyak entry', function (): void {
        $entries = [];
        for ($i = 0; $i < 201; $i++) {
            $entries["f{$i}.txt"] = random_bytes(16);
        }

        $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.xlsx', 'application/zip', secZipBytes($entries));

        postJson('/api/employees/import', ['upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload_id']);
    });

    it('menolak XLSX bomb dengan preamble ASCII sebelum header ZIP', function (): void {
        $bytes = str_repeat('PADDING-', 64) . secZipBytes(['xl/worksheets/sheet1.xml' => str_repeat('0', 8 * 1024 * 1024)]);

        expect(str_starts_with($bytes, "PK\x03\x04"))->toBeFalse();

        $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.xlsx', 'application/zip', $bytes);

        postJson('/api/employees/import', ['upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload_id']);
    });

    it('menolak berkas .xlsx yang bukan arsip ZIP valid (fail-closed)', function (): void {
        $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.xlsx', 'application/zip', str_repeat('bukan-zip-', 100));

        postJson('/api/employees/import', ['upload_id' => $upload->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['upload_id']);
    });

    it('tetap menerima CSV biasa (bukan ZIP)', function (): void {
        $csv = implode("\n", [
            'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        ]);
        $upload = completedChunkedUpload($this->user, 'import_spreadsheet', 'karyawan.csv', 'text/plain', $csv);

        postJson('/api/employees/import', ['upload_id' => $upload->id])->assertOk();
    });
});
