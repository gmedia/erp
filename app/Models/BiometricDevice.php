<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\BiometricDeviceFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Perangkat absensi biometrik yang mengirim punch ke ERP (T6D-PR7, #1397).
 * Token perangkat hanya disimpan sebagai hash; nilai plaintext hanya ditampilkan sekali saat dibuat.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $serial_number
 * @property string $token_hash
 * @property Carbon|null $last_seen_at
 * @property bool $is_active
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Collection<int, BiometricAttendanceLog> $logs
 *
 * @method static \Database\Factories\BiometricDeviceFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class BiometricDevice extends Model
{
    /** @use HasFactory<BiometricDeviceFactory> */
    use HasFactory;

    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'serial_number',
        'token_hash',
        'last_seen_at',
        'is_active',
    ];

    /**
     * Hash token tidak pernah ikut serialisasi API.
     *
     * @var list<string>
     */
    protected $hidden = [
        'token_hash',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'last_seen_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<BiometricAttendanceLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(BiometricAttendanceLog::class);
    }
}
