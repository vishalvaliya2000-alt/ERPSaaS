<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'category',
        'title',
        'message',
        'priority',
        'read',
        'entity_type',
        'entity_id',
    ];

    protected $casts = [
        'read' => 'boolean',
    ];
}
