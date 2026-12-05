<?php

namespace App\Models;

use App\Services\Push\PushPanel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R6.1 (B176, B178): where to push for one browser a person is signed in on, for one panel. One row per browser and panel; the
 * push service's address is a browser's, shared by its panels, and belongs to whoever last signed in on it.
 */
class UserWebPushSubscription extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'last_seen_at';

    protected $fillable = ['user_id', 'panel', 'device_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth'];

    protected $casts = ['panel' => PushPanel::class];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
