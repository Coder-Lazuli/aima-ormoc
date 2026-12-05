<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R6.1: where to push for one phone a donor is signed in on. One row per trusted device; the token is the push
 * service's address for that phone and is unique, because a phone belongs to whoever last signed in on it.
 */
class UserPushToken extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'last_seen_at';

    protected $fillable = ['user_id', 'device_id', 'token'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
