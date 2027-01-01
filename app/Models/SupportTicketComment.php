<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Comment or internal note on a customer support ticket (#2291).
 *
 * @property int $id
 * @property string $ulid
 * @property int $support_ticket_id
 * @property int $company_id
 * @property string $author_type
 * @property int|null $author_user_id
 * @property int|null $portal_account_id
 * @property string $body
 * @property bool $is_internal
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SupportTicket $ticket
 * @property-read Company $company
 * @property-read User|null $authorUser
 * @property-read PortalAccount|null $portalAccount
 *
 * @mixin \Eloquent
 */
class SupportTicketComment extends Model
{
    use HasPublicUlid;

    public const AUTHOR_STAFF = 'staff';

    public const AUTHOR_CUSTOMER = 'customer';

    /** @var list<string> */
    public const AUTHOR_TYPES = [
        self::AUTHOR_STAFF,
        self::AUTHOR_CUSTOMER,
    ];

    /** @var list<string> */
    protected $fillable = [
        'support_ticket_id',
        'company_id',
        'author_type',
        'author_user_id',
        'portal_account_id',
        'body',
        'is_internal',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'support_ticket_id' => 'integer',
        'company_id' => 'integer',
        'author_user_id' => 'integer',
        'portal_account_id' => 'integer',
        'is_internal' => 'boolean',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function authorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    public function portalAccount(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class);
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
