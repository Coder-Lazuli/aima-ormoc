<?php

namespace App\Models;

use App\Enums\NotificationCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NotificationType extends Model
{
    protected $table = 'notification_types';

    public $timestamps = false;

    protected $fillable = [
        'code',
        'category',
        'description',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'category' => NotificationCategory::class,
            'active' => 'boolean',
        ];
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'type');
    }
}
