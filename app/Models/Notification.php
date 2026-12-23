<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasOpaquePublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notification extends Model
{
    use BelongsToTenant, HasOpaquePublicId;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'category',
        'title',
        'message',
        'priority',
        'read',
        'entity_type',
        'entity_id',
        'dedup_key',
        'action_url',
        'metadata',
    ];

    protected $casts = [
        'read' => 'boolean',
        'metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
