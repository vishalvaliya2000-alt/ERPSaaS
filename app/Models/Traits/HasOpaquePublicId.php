<?php

namespace App\Models\Traits;

trait HasOpaquePublicId
{
    public static function bootHasOpaquePublicId(): void
    {
        static::creating(function ($model): void {
            if (empty($model->public_id)) {
                $model->public_id = bin2hex(random_bytes(16));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $column = $field ?? $this->getRouteKeyName();

        if ($column === 'public_id') {
            if (! is_string($value) || ! preg_match('/^[a-f0-9]{32}$/', $value)) {
                return null;
            }
        }

        return $this->where($column, $value)->first();
    }
}
