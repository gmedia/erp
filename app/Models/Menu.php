<?php

namespace App\Models;

use Database\Factories\MenuFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property string $name
 * @property string $display_name
 * @property string $icon
 * @property string|null $url
 * @property int|null $parent_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Menu> $children
 * @property-read int|null $children_count
 * @property-read Menu|null $parent
 * @property-read Collection<int, Permission> $permissions
 * @property-read int|null $permissions_count
 *
 * @method static \Database\Factories\MenuFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereDisplayName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereIcon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereParentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Menu whereUrl($value)
 *
 * @mixin \Eloquent
 */
class Menu extends Model
{
    /** @use HasFactory<MenuFactory> */
    use HasFactory;

    public const CATALOG_CACHE_KEY = 'app.menus.catalog';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'display_name',
        'parent_id',
        'icon',
        'url',
    ];

    public static function clearCatalogCache(): void
    {
        Cache::forget(self::CATALOG_CACHE_KEY);
    }

    /**
     * Normalize a menu URL to a single leading slash, or null when empty.
     */
    public static function normalizeUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $normalized = ltrim(trim($url), '/');

        return $normalized !== '' ? "/{$normalized}" : null;
    }

    /**
     * Lightweight raw menu catalog used to build the sidebar tree without hydrating
     * Eloquent models on every request.
     *
     * @return list<array{
     *     id: int,
     *     parent_id: int|null,
     *     name: string,
     *     display_name: string,
     *     icon: string,
     *     url: string|null,
     *     permission_ids: list<int>
     * }>
     */
    public static function cachedCatalog(): array
    {
        /** @var list<array{id: int, parent_id: int|null, name: string, display_name: string, icon: string, url: string|null, permission_ids: list<int>}> $catalog */
        $catalog = Cache::remember(
            self::CATALOG_CACHE_KEY,
            now()->addSeconds(300),
            static function (): array {
                $catalog = [];

                foreach (static::query()->with('permissions:id')->orderBy('id')->get() as $menu) {
                    /** @var list<int> $permissionIds */
                    $permissionIds = $menu->permissions
                        ->pluck('id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->values()
                        ->all();

                    $catalog[] = [
                        'id' => (int) $menu->id,
                        'parent_id' => $menu->parent_id !== null ? (int) $menu->parent_id : null,
                        'name' => (string) $menu->name,
                        'display_name' => (string) $menu->display_name,
                        'icon' => (string) $menu->icon,
                        'url' => $menu->url !== null ? (string) $menu->url : null,
                        'permission_ids' => $permissionIds,
                    ];
                }

                return $catalog;
            },
        );

        return $catalog;
    }

    protected static function booted(): void
    {
        static::saved(static function (): void {
            self::clearCatalogCache();
        });

        static::deleted(static function (): void {
            self::clearCatalogCache();
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Menu::class);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    public function children(): HasMany
    {
        return $this->hasMany(Menu::class, 'parent_id');
    }
}
