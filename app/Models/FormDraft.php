<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R8.4: the unfinished entry of a multi-step create form, for the person filling it in (see FormDrafts). The entry is
 * encrypted: it is kept only for what the form lists as keepable, which is never typed details of a person not on record.
 */
class FormDraft extends Model
{
    protected $fillable = ['user_id', 'scope', 'form_key', 'data', 'expires_at'];

    protected function casts(): array
    {
        return [
            'data' => 'encrypted:array',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
