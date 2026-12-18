<?php

use App\Models\Menu;
use App\Models\Permission;
use App\Support\I18n\LocaleCatalog;
use App\Support\I18n\ModularFileLoader;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

/**
 * Run the callback with a fresh temp dir that is always removed afterwards.
 *
 * @param  callable(string): void  $callback
 */
function withModularTempDir(callable $callback): void
{
    $dir = modularTempDir();

    try {
        $callback($dir);
    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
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

function modularDemoSeederForPath(string $path): DatabaseSeeder
{
    return new class($path) extends DatabaseSeeder
    {
        public function __construct(private string $path) {}

        public function runModularDemoSeedersNow(): void
        {
            $this->runModularDemoSeeders();
        }

        protected function modularDemoSeedersPath(): string
        {
            return $this->path;
        }
    };
}

test('LocaleCatalog merges root json and module files alphabetically without dropping nested siblings', function () {
    $dir = modularTempDir();

    try {
        modularWrite("{$dir}/en.json", modularJson(['Hello' => 'Root', 'menu' => ['root_item' => 'Root item']]));
        modularWrite("{$dir}/en/beta.json", modularJson(['menu' => ['beta_item' => 'Beta']]));
        modularWrite("{$dir}/en/alpha.json", modularJson(['menu' => ['alpha_item' => 'Alpha'], 'Only alpha' => 'A']));

        $catalog = LocaleCatalog::load('en', $dir);

        expect($catalog['Hello'])->toBe('Root')
            ->and($catalog['Only alpha'])->toBe('A')
            ->and($catalog['menu'])->toBe([
                'root_item' => 'Root item',
                'alpha_item' => 'Alpha',
                'beta_item' => 'Beta',
            ])
            ->and(array_map('basename', LocaleCatalog::files('en', $dir)))->toBe(['en.json', 'alpha.json', 'beta.json']);

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('LocaleCatalog tolerates a missing module directory, gitkeep only and a missing root file', function () {
    $dir = modularTempDir();

    try {
        modularWrite("{$dir}/en.json", modularJson(['a' => '1']));
        modularWrite("{$dir}/id/.gitkeep", '');
        modularWrite("{$dir}/id/only-module.json", modularJson(['b' => '2']));

        expect(LocaleCatalog::load('en', $dir))->toBe(['a' => '1'])
            ->and(LocaleCatalog::load('id', $dir))->toBe(['b' => '2'])
            ->and(LocaleCatalog::load('fr', $dir))->toBe([])
            ->and(LocaleCatalog::files('fr', $dir))->toBe([]);

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('LocaleCatalog rejects an invalid module file', function () {
    $dir = modularTempDir();

    try {
        modularWrite("{$dir}/en/broken.json", '{not json');

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class);

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('ModularFileLoader resolves root and module keys for en and id through the translator', function () {
    $dir = modularTempDir();

    try {
        modularWrite("{$dir}/en.json", modularJson(['Root key' => 'Root EN']));
        modularWrite("{$dir}/en/alpha.json", modularJson(['Alpha key' => 'Alpha EN']));
        modularWrite("{$dir}/id.json", modularJson(['Root key' => 'Root ID']));
        modularWrite("{$dir}/id/beta.json", modularJson(['Beta key' => 'Beta ID']));

        $translator = new Translator(new ModularFileLoader(new Filesystem, [$dir]), 'en');

        expect($translator->get('Root key', [], 'en'))->toBe('Root EN')
            ->and($translator->get('Alpha key', [], 'en'))->toBe('Alpha EN')
            ->and($translator->get('Root key', [], 'id'))->toBe('Root ID')
            ->and($translator->get('Beta key', [], 'id'))->toBe('Beta ID');

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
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

    try {
        modularWrite("{$dir}/en/runtime.json", modularJson(['Runtime module key' => 'Runtime EN']));
        modularWrite("{$dir}/id/runtime.json", modularJson(['Runtime module key' => 'Runtime ID']));
        $loader->addJsonPath($dir);

        app('translator')->setLoaded([]);

        expect(__('Runtime module key', [], 'en'))->toBe('Runtime EN')
            ->and(__('Runtime module key', [], 'id'))->toBe('Runtime ID');

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('MenuSeeder seeds drop-in menu files idempotently and ignores an empty directory', function () {
    $dir = modularTempDir();

    try {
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

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('PermissionSeeder seeds drop-in permission files idempotently and ignores an empty directory', function () {
    $dir = modularTempDir();

    try {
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

    } finally {
        (new Filesystem)->deleteDirectory($dir);
    }
});

test('shipped modular seeder directories are present and safe to load', function () {
    expect(is_dir(database_path('seeders/menus')))->toBeTrue()
        ->and(is_dir(database_path('seeders/permissions')))->toBeTrue()
        ->and(is_dir(database_path('seeders/demo')))->toBeTrue()
        ->and(is_dir(lang_path('en')))->toBeTrue()
        ->and(is_dir(lang_path('id')))->toBeTrue();
});

test('DatabaseSeeder runs modular demo seeders alphabetically and ignores empty or hidden files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/.gitkeep", '');
        modularWrite("{$dir}/.hidden.php", "<?php\n\nthrow new RuntimeException('hidden file must not load');\n");
        modularWrite("{$dir}/nested/10-nested.php", "<?php\n\nthrow new RuntimeException('nested file must not load');\n");

        $seeder = modularDemoSeederForPath($dir);
        $log = "{$dir}/order.log";
        $logExport = var_export($log, true);

        $seeder->runModularDemoSeedersNow();

        expect(file_exists($log))->toBeFalse()
            ->and(DB::table('settings')->where('key', 'modular_demo_probe')->exists())->toBeFalse();

        modularWrite("{$dir}/20-second.php", <<<PHP
<?php

use Illuminate\\Database\\Seeder;

return new class extends Seeder
{
    public function run(): void
    {
        file_put_contents({$logExport}, 'second' . PHP_EOL, FILE_APPEND);
    }
};
PHP);

        modularWrite("{$dir}/10-first.php", <<<PHP
<?php

use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\DB;

return new class extends Seeder
{
    public function run(): void
    {
        file_put_contents({$logExport}, 'first' . PHP_EOL, FILE_APPEND);
        DB::table('settings')->updateOrInsert(
            ['key' => 'modular_demo_probe'],
            ['group' => 'demo', 'value' => 'first', 'type' => 'string', 'created_at' => now(), 'updated_at' => now()],
        );
    }
};
PHP);

        $seeder->runModularDemoSeedersNow();
        $seeder->runModularDemoSeedersNow();

        expect(file_get_contents($log))->toBe("first\nsecond\nfirst\nsecond\n")
            ->and(DB::table('settings')->where('key', 'modular_demo_probe')->count())->toBe(1)
            ->and(DB::table('settings')->where('key', 'modular_demo_probe')->value('value'))->toBe('first');
    });
});

test('DatabaseSeeder rejects invalid demo seeder filenames and non-Seeder drop-ins', function () {
    withModularTempDir(function (string $dir) {
        $seeder = modularDemoSeederForPath($dir);

        modularWrite("{$dir}/10_bad_name.php", "<?php\n\nreturn [];\n");

        expect(fn () => $seeder->runModularDemoSeedersNow())
            ->toThrow(RuntimeException::class, '10_bad_name.php');

        unlink("{$dir}/10_bad_name.php");
        modularWrite("{$dir}/10-not-seeder.php", "<?php\n\nreturn [];\n");

        expect(fn () => $seeder->runModularDemoSeedersNow())
            ->toThrow(RuntimeException::class, '10-not-seeder.php');
    });
});

test('LocaleCatalog rejects an unsafe locale instead of touching the filesystem', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/a.json", modularJson(['a' => '1']));
        modularWrite("{$dir}/foo.json", modularJson(['leak' => 'x']));

        foreach (['../foo', '*', 'en/../en', '', 'e n'] as $locale) {
            expect(LocaleCatalog::files($locale, "{$dir}/en"))->toBe([])
                ->and(LocaleCatalog::moduleFiles($locale, "{$dir}/en"))->toBe([])
                ->and(LocaleCatalog::load($locale, "{$dir}/en"))->toBe([]);
        }
    });
});

test('LocaleCatalog ignores directories named like json files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/real.json", modularJson(['a' => '1']));
        mkdir("{$dir}/en/fake.json", 0777, true);

        expect(array_map('basename', LocaleCatalog::moduleFiles('en', $dir)))->toBe(['real.json'])
            ->and(LocaleCatalog::load('en', $dir))->toBe(['a' => '1']);
    });
});

test('LocaleCatalog rejects a JSON list but accepts an empty object', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/empty.json", '{}');

        expect(LocaleCatalog::load('en', $dir))->toBe([]);

        modularWrite("{$dir}/en/list.json", '["a","b"]');

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class, 'list.json');
    });
});

test('LocaleCatalog throws on a duplicate leaf key between root and module files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en.json", modularJson(['menu' => ['shared' => 'root']]));
        modularWrite("{$dir}/en/a.json", modularJson(['menu' => ['shared' => 'module']]));

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class, 'menu.shared');
    });
});

test('LocaleCatalog throws on a duplicate leaf key between two module files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/a.json", modularJson(['Same' => '1']));
        modularWrite("{$dir}/en/b.json", modularJson(['Same' => '2']));

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class, 'Same');
    });
});

test('LocaleCatalog throws on a scalar versus array type collision in either direction', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en.json", modularJson(['menu' => 'scalar']));
        modularWrite("{$dir}/en/a.json", modularJson(['menu' => ['child' => 'x']]));

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class, 'menu');
    });

    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en.json", modularJson(['menu' => ['child' => 'x']]));
        modularWrite("{$dir}/en/a.json", modularJson(['menu' => 'scalar']));

        expect(fn () => LocaleCatalog::load('en', $dir))->toThrow(RuntimeException::class, 'menu');
    });
});

test('ModularFileLoader throws on a leaf key collision between module files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/a.json", modularJson(['menu' => ['x' => '1']]));
        modularWrite("{$dir}/en/b.json", modularJson(['menu' => ['x' => '2']]));

        $translator = new Translator(new ModularFileLoader(new Filesystem, [$dir]), 'en');

        expect(fn () => $translator->get('menu', [], 'en'))->toThrow(RuntimeException::class, 'menu.x');
    });
});

test('GET /api/locale/translations returns keys that live in modular files', function () {
    withModularTempDir(function (string $dir) {
        modularWrite("{$dir}/en/endpoint.json", modularJson(['Endpoint module key' => 'Endpoint EN']));

        $original = app()->make('path.lang');
        app()->useLangPath($dir);

        try {
            modularWrite("{$dir}/en.json", modularJson(['Endpoint root key' => 'Root EN']));

            $this->getJson('/api/locale/translations')
                ->assertOk()
                ->assertJsonPath('translations.Endpoint module key', 'Endpoint EN')
                ->assertJsonPath('translations.Endpoint root key', 'Root EN');
        } finally {
            app()->useLangPath($original);
        }
    });
});

test('seeders reject a drop-in definition file that is not a list of arrays', function () {
    withModularTempDir(function (string $dir) {
        $menuSeeder = new class($dir) extends MenuSeeder
        {
            public function __construct(private string $path) {}

            protected function modularMenusPath(): string
            {
                return $this->path;
            }
        };

        $this->seed(PermissionSeeder::class);

        modularWrite("{$dir}/10-assoc.php", "<?php\n\nreturn ['name' => 'x', 'display_name' => 'X'];\n");
        expect(fn () => $menuSeeder->run())->toThrow(RuntimeException::class, '10-assoc.php');

        unlink("{$dir}/10-assoc.php");
        modularWrite("{$dir}/10-scalar.php", "<?php\n\nreturn ['not-an-array'];\n");
        expect(fn () => $menuSeeder->run())->toThrow(RuntimeException::class, '10-scalar.php');
    });
});

test('MenuSeeder throws on a duplicate menu name including nested children', function () {
    withModularTempDir(function (string $dir) {
        $menuSeeder = new class($dir) extends MenuSeeder
        {
            public function __construct(private string $path) {}

            protected function modularMenusPath(): string
            {
                return $this->path;
            }
        };

        $this->seed(PermissionSeeder::class);

        modularWrite("{$dir}/10-dup.php", <<<'PHP'
<?php

return [
    [
        'name' => 'dup_parent',
        'display_name' => 'Dup Parent',
        'permissions' => [],
        'icon' => 'LayoutGrid',
        'url' => 'dup',
        'child' => [
            ['name' => 'dup_child', 'display_name' => 'Dup Child', 'permissions' => [], 'icon' => 'LayoutGrid', 'url' => 'dup/child', 'child' => []],
            ['name' => 'dup_child', 'display_name' => 'Dup Child 2', 'permissions' => [], 'icon' => 'LayoutGrid', 'url' => 'dup/child2', 'child' => []],
        ],
    ],
];
PHP);

        expect(fn () => $menuSeeder->run())->toThrow(RuntimeException::class, 'dup_child');
    });
});

test('PermissionSeeder throws on a duplicate permission name against the monolithic list', function () {
    withModularTempDir(function (string $dir) {
        $permissionSeeder = new class($dir) extends PermissionSeeder
        {
            public function __construct(private string $path) {}

            protected function modularPermissionsPath(): string
            {
                return $this->path;
            }
        };

        modularWrite("{$dir}/10-dup.php", <<<'PHP'
<?php

return [
    ['name' => 'department', 'display_name' => 'Department Again', 'child' => []],
];
PHP);

        expect(fn () => $permissionSeeder->run())->toThrow(RuntimeException::class, 'department');
    });
});
