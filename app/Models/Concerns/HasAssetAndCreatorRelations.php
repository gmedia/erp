<?php

namespace App\Models\Concerns;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasAssetAndCreatorRelations
{
    /**
     * Aset yang sudah dihapus tetap dimuat agar riwayatnya terbaca; kueri khusus aset aktif memakai withoutTrashed().
     *
     * @return BelongsTo<Asset, $this>
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
