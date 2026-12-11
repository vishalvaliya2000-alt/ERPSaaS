<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

class TenantSequenceService
{
    /**
     * Allocate the next unique sequential identifier scoped to a tenant and table column.
     * Must be invoked inside an active transaction or will wrap the read-lock in one.
     */
    public static function nextNumber(
        int $tenantId,
        string $table,
        string $column,
        string $prefix,
        int $padLength = 3,
        string $separator = '-'
    ): string {
        $allocate = function () use ($tenantId, $table, $column, $prefix, $padLength, $separator): string {
            // Serialize per-tenant allocation by row-locking the tenant record cleanly.
            Tenant::where('id', $tenantId)->lockForUpdate()->firstOrFail();

            $needle = $prefix.$separator;
            $existing = DB::table($table)
                ->where('tenant_id', $tenantId)
                ->where($column, 'like', $needle.'%')
                ->pluck($column);

            $maxSeq = 0;
            $pattern = '/^'.preg_quote($needle, '/').'(\d+)$/';
            foreach ($existing as $val) {
                if (is_string($val) && preg_match($pattern, $val, $matches)) {
                    $num = (int) $matches[1];
                    if ($num > $maxSeq) {
                        $maxSeq = $num;
                    }
                }
            }

            $next = $maxSeq + 1;

            return $needle.str_pad((string) $next, $padLength, '0', STR_PAD_LEFT);
        };

        if (DB::transactionLevel() > 0) {
            return $allocate();
        }

        return DB::transaction($allocate);
    }
}
