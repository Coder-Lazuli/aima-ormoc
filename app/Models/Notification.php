<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notification extends Model
{
    protected $table = 'notifications';

    public $timestamps = false;

    protected $fillable = [
        'type',
        'notification',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => 'integer',
            'notification' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(NotificationType::class, 'type');
    }

    public function audience(): HasMany
    {
        return $this->hasMany(NotificationAudience::class, 'notification_id');
    }
}
