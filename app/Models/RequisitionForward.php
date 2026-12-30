<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a requisition's chain of custody: a person forwarded the
 * requisition to another person (who was notified in-app and by email).
 * Forwarding is NOT an approval — the mandatory approval chain is unchanged.
 */
class RequisitionForward extends Model
{
    protected $fillable = [
        'requisition_id',
        'from_user_id',
        'to_user_id',
        'note',
    ];

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }
}
