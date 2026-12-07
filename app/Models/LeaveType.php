<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Jenis cuti (T3A-PR3a, #1046).
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string $default_days_per_year
 * @property bool $is_paid
 * @property bool $requires_attachment
 * @property string $carry_over_max_days
 * @property bool $is_active
 */
class LeaveType extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'default_days_per_year',
        'is_paid',
        'requires_attachment',
        'carry_over_max_days',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'default_days_per_year' => 'decimal:2',
        'is_paid' => 'boolean',
        'requires_attachment' => 'boolean',
        'carry_over_max_days' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function balances(): HasMany
    {
        return $this->hasMany(EmployeeLeaveBalance::class);
    }

    public function requests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }
}
