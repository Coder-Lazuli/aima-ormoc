<?php

namespace App\Models;

use App\Enums\DonorNotificationGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R6.4: one group of operational notices a donor has switched off. A group with no row is on.
 */
class DonorNotificationPreference extends Model
{
    public $timestamps = false;

    protected $table = 'donor_notification_preferences';

    protected $fillable = [
        'donor_acc_id',
        'group',
    ];

    protected function casts(): array
    {
        return [
            'group' => DonorNotificationGroup::class,
        ];
    }

    public function donorAccount(): BelongsTo
    {
        return $this->belongsTo(DonorAccount::class, 'donor_acc_id');
    }
}
