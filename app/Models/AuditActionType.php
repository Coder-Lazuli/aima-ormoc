<?php

namespace App\Models;

use App\Enums\AuditCategory;
use Illuminate\Database\Eloquent\Model;

class AuditActionType extends Model
{
    protected $table = 'audit_action_types';

    public $timestamps = false;

    protected $fillable = [
        'code',
        'category',
        'description',
        'active',
        'contains_personal_info',
    ];

    protected function casts(): array
    {
        return [
            'category' => AuditCategory::class,
            'active' => 'boolean',
            'contains_personal_info' => 'boolean',
        ];
    }
}
