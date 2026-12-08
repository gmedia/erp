<?php

use App\Models\Menu;
use App\Models\Permission;
use App\Support\I18n\LocaleCatalog;
use App\Support\I18n\ModularFileLoader;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Translation\Translator;

uses(RefreshDatabase::class)->group('architecture');

/**
 * Fresh temp directory per test; removed again by the caller.
 */
function modularTempDir(): string
{
    $dir = sys_get_temp_dir() . '/modular-hot-files-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    return $dir;
}

function modularWrite(string $path, string $contents): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }

    file_put_contents($path, $contents);
}

function modularJson(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR);
}

test('LocaleCatalog merges root json and module files alphabetically without dropping nested siblings', function () {
    $dir = modularTempDir();

    modularWrite("{$dir}/en.json", modularJson(['Hello' => 'Root', 'menu' => ['root_item' => 'Root item', 'shared' => 'from root']]));
    modularWrite("{$dir}/en/beta.json", modularJson(['menu' => ['beta_item' => 'Beta', 'shared' => 'from beta']]));
    modularWrite("{$dir}/en/alpha.json", modularJson(['menu' => ['alpha_item' => 'Alpha', 'shared' => 'from alpha'], 'Only alpha' => 'A']));

    $catalog = LocaleCatalog::load('en', $dir);

    expect($catalog['Hello'])->toBe('Root')
        ->and($catalog['Only alpha'])->toBe('A')
        ->and($catalog['menu'])->toBe([
            'root_item' => 'Root item',
            'shared' => 'from beta',
            'alpha_item' => 'Alpha',
            'beta_item' => 'Beta',
        ])
        ->and(array_map('basename', LocaleCatalog::files('en', $dir)))->toBe(['en.json', 'alpha.json', 'beta.json']);

    (new Filesystem)->deleteDirectory($dir);
});

test('LocaleCatalog tolerates a missing module directory, gitkeep only and a missing root file', function () {
    $dir = modularTempDir();

    modularWrite("{$dir}/en.json", modularJson(['a' => '1']));
    modularWrite("{$dir}/id/.gitkeep", '');
    modularWrite("{$dir}/id/only-module.json", modularJson(['b' => '2']));

    expect(LocaleCatalog::load('en', $dir))->toBe(['a' => '1'])
        ->and(LocaleCatalog::load('id', $dir))->toBe(['b' => '2'])
        ->and(LocaleCatalog::load('fr', $dir))->toBe([])
        ->and(LocaleCatalog::files('fr', $dir))->toBe([]);

    (new Filesystem)->deleteDirectory($dir);
});

test('LocaleCatalog rejects an invalid module file', function () {
    $dir = modularTempDir();
    modularWrite("{$dir}/en/broken.json", '{not json');

    expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class);

    (new Filesystem)->deleteDirectory($dir);
});

test('ModularFileLoader resolves root and module keys for en and id through the translator', function () {
    $dir = modularTempDir();

    modularWrite("{$dir}/en.json", modularJson(['Root key' => 'Root EN']));
    modularWrite("{$dir}/en/alpha.json", modularJson(['Alpha key' => 'Alpha EN']));
    modularWrite("{$dir}/id.json", modularJson(['Root key' => 'Root ID']));
    modularWrite("{$dir}/id/beta.json", modularJson(['Beta key' => 'Beta ID']));

    $translator = new Translator(new ModularFileLoader(new Filesystem, [$dir]), 'en');

    expect($translator->get('Root key', [], 'en'))->toBe('Root EN')
        ->and($translator->get('Alpha key', [], 'en'))->toBe('Alpha EN')
        ->and($translator->get('Root key', [], 'id'))->toBe('Root ID')
        ->and($translator->get('Beta key', [], 'id'))->toBe('Beta ID');

    (new Filesystem)->deleteDirectory($dir);
});

test('the application translator uses ModularFileLoader and keeps root lang json keys working', function () {
    expect(app('translation.loader'))->toBeInstanceOf(ModularFileLoader::class);

    $root = LocaleCatalog::load('en', lang_path());
    $flatKey = collect($root)->filter(fn ($value) => is_string($value))->keys()->first();

    expect($flatKey)->not->toBeNull()
        ->and(__($flatKey))->toBe($root[$flatKey]);
});

test('application translator reads a module key at runtime for both locales', function () {
    $loader = app('translation.loader');
    $dir = modularTempDir();

    modularWrite("{$dir}/en/runtime.json", modularJson(['Runtime module key' => 'Runtime EN']));
    modularWrite("{$dir}/id/runtime.json", modularJson(['Runtime module key' => 'Runtime ID']));
    $loader->addJsonPath($dir);

    app('translator')->setLoaded([]);

    expect(__('Runtime module key', [], 'en'))->toBe('Runtime EN')
        ->and(__('Runtime module key', [], 'id'))->toBe('Runtime ID');

    (new Filesystem)->deleteDirectory($dir);
});

test('MenuSeeder seeds drop-in menu files idempotently and ignores an empty directory', function () {
    $dir = modularTempDir();
    modularWrite("{$dir}/.gitkeep", '');

    $seederFor = fn (string $path): MenuSeeder => new class($path) extends MenuSeeder
    {
        public function __construct(private string $path) {}

        protected function modularMenusPath(): string
        {
            return $this->path;
        }
    };

    $this->seed(PermissionSeeder::class);
    $seederFor($dir)->run();
    $baseline = Menu::count();

    expect($baseline)->toBeGreaterThan(0)
        ->and(Menu::where('name', 'drop_in_menu')->exists())->toBeFalse();

    modularWrite("{$dir}/10-extra.php", <<<'PHP'
<?php

return [
    [
        'name' => 'drop_in_menu',
        'display_name' => 'Drop In Menu',
        'permissions' => ['department'],
        'icon' => 'LayoutGrid',
        'url' => 'drop-in',
        'child' => [
            ['name' => 'drop_in_child', 'display_name' => 'Drop In Child', 'permissions' => [], 'icon' => 'LayoutGrid', 'url' => 'drop-in/child', 'child' => []],
        ],
    ],
];
PHP);

    $seederFor($dir)->run();
    $seederFor($dir)->run();

    $parent = Menu::where('name', 'drop_in_menu')->firstOrFail();

    expect(Menu::count())->toBe($baseline + 2)
        ->and(Menu::where('name', 'drop_in_child')->firstOrFail()->parent_id)->toBe($parent->id)
        ->and($parent->permissions()->pluck('name')->all())->toBe(['department']);

    (new Filesystem)->deleteDirectory($dir);
});

test('PermissionSeeder seeds drop-in permission files idempotently and ignores an empty directory', function () {
    $dir = modularTempDir();
    modularWrite("{$dir}/.gitkeep", '');

    $seederFor = fn (string $path): PermissionSeeder => new class($path) extends PermissionSeeder
    {
        public function __construct(private string $path) {}

        protected function modularPermissionsPath(): string
        {
            return $this->path;
        }
    };

    $seederFor($dir)->run();
    $baseline = Permission::count();

    expect($baseline)->toBeGreaterThan(0);

    modularWrite("{$dir}/10-extra.php", <<<'PHP'
<?php

return [
    [
        'name' => 'drop_in_perm',
        'display_name' => 'Drop In Permission',
        'child' => [
            ['name' => 'drop_in_perm.view', 'display_name' => 'Lihat Drop In', 'child' => []],
        ],
    ],
];
PHP);

    $seederFor($dir)->run();
    $seederFor($dir)->run();

    $parent = Permission::where('name', 'drop_in_perm')->firstOrFail();

    expect(Permission::count())->toBe($baseline + 2)
        ->and(Permission::where('name', 'drop_in_perm.view')->firstOrFail()->parent_id)->toBe($parent->id);

    (new Filesystem)->deleteDirectory($dir);
});

test('shipped modular seeder directories are present and safe to load', function () {
    expect(is_dir(database_path('seeders/menus')))->toBeTrue()
        ->and(is_dir(database_path('seeders/permissions')))->toBeTrue()
        ->and(is_dir(lang_path('en')))->toBeTrue()
        ->and(is_dir(lang_path('id')))->toBeTrue();
});
