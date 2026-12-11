<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Laravel\Sanctum\HasApiTokens;

/**
 * Akun portal eksternal pelanggan/vendor (T5B-PR1, #1292).
 *
 * Terpisah total dari `User` internal: tidak punya employee/RBAC, tidak boleh memakai `/api/*`
 * umum, dan setiap kueri portal wajib dikunci ke `(company_id, customer_id | supplier_id)`.
 * URL publik memakai `ulid` (Rule 10); PK bigint tetap untuk FK dan relasi.
 *
 * Invariant domain ditegakkan saat `saving`:
 * - `portal_type = customer` wajib `customer_id` terisi, `supplier_id` null, dan customer
 *   berasal dari `company_id` yang sama.
 * - `portal_type = supplier` wajib `supplier_id` terisi, `customer_id` null, dan supplier
 *   berasal dari `company_id` yang sama.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $portal_type
 * @property int|null $customer_id
 * @property int|null $supplier_id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Customer|null $customer
 * @property-read Supplier|null $supplier
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PortalAccount newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PortalAccount newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|PortalAccount query()
 *
 * @mixin \Eloquent
 */
class PortalAccount extends Authenticatable
{
    use HasApiTokens, HasPublicUlid;

    public const TYPE_CUSTOMER = 'customer';

    public const TYPE_SUPPLIER = 'supplier';

    public const TYPES = [self::TYPE_CUSTOMER, self::TYPE_SUPPLIER];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'portal_type',
        'customer_id',
        'supplier_id',
        'name',
        'email',
        'password',
        'is_active',
        'created_by_user_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $account): void {
            $account->assertPartyInvariant();
        });

        // Hapus akun harus mencabut seluruh token portalnya, bukan hanya mengandalkan FK DB.
        static::deleting(function (self $account): void {
            $account->tokens()->delete();
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isCustomer(): bool
    {
        return $this->portal_type === self::TYPE_CUSTOMER;
    }

    public function isSupplier(): bool
    {
        return $this->portal_type === self::TYPE_SUPPLIER;
    }

    /**
     * Ability Sanctum yang wajib dimiliki token akun ini (`portal:customer` / `portal:supplier`).
     */
    public function tokenAbility(): string
    {
        return 'portal:' . $this->portal_type;
    }

    /**
     * Pihak (`Customer`/`Supplier`) yang ditautkan, sesuai `portal_type`.
     */
    public function party(): Customer|Supplier|null
    {
        return match ($this->portal_type) {
            self::TYPE_CUSTOMER => $this->customer,
            self::TYPE_SUPPLIER => $this->supplier,
            default => null,
        };
    }

    /**
     * Fail-closed: akun portal tidak boleh ada tanpa pihak yang sah di perusahaan yang sama.
     */
    public function assertPartyInvariant(): void
    {
        if (! in_array($this->portal_type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid portal_type for portal account.');
        }

        $customerId = $this->customer_id;
        $supplierId = $this->supplier_id;

        if ($this->isCustomer()) {
            if ($customerId === null || $supplierId !== null) {
                throw new InvalidArgumentException('Customer portal accounts require customer_id and no supplier_id.');
            }

            $partyCompanyId = Customer::query()->whereKey($customerId)->value('company_id');
        } else {
            if ($supplierId === null || $customerId !== null) {
                throw new InvalidArgumentException('Supplier portal accounts require supplier_id and no customer_id.');
            }

            $partyCompanyId = Supplier::query()->whereKey($supplierId)->value('company_id');
        }

        if ($partyCompanyId === null || (int) $partyCompanyId !== (int) $this->company_id) {
            throw new InvalidArgumentException('Portal account party must belong to the same company.');
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
