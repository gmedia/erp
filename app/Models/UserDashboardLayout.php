<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Preferensi layout widget dasbor milik satu pengguna pada satu perusahaan (#2308).
 *
 * @property int $id
 * @property int $user_id
 * @property int $company_id
 * @property array<string, mixed> $layout_json
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read Company $company
 */
class UserDashboardLayout extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'company_id',
        'layout_json',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'layout_json' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
