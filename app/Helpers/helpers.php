<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

if (! function_exists('formatINR')) {
    function formatINR($amount): string
    {
        if ($amount === null || ! is_numeric($amount)) {
            return '₹0';
        }
        $amt = (float) $amount;

        return '₹'.number_format($amt, 0, '.', ',');
    }
}

if (! function_exists('formatCompactINR')) {
    function formatCompactINR($amount): string
    {
        if ($amount === null || ! is_numeric($amount)) {
            return '₹0';
        }
        $amt = (float) $amount;
        if (abs($amt) >= 10000000) {
            return '₹'.number_format($amt / 10000000, 2).' Cr';
        }
        if (abs($amt) >= 100000) {
            return '₹'.number_format($amt / 100000, 2).' L';
        }
        if (abs($amt) >= 1000) {
            return '₹'.number_format($amt / 1000, 1).' k';
        }

        return '₹'.number_format($amt, 0);
    }
}

if (! function_exists('formatQuantity')) {
    function formatQuantity($qty, string $uom = 'KG'): string
    {
        if ($qty === null || ! is_numeric($qty)) {
            return "0 {$uom}";
        }

        return number_format((float) $qty, 0)." {$uom}";
    }
}

if (! function_exists('formatWeightMT')) {
    function formatWeightMT($qty): string
    {
        if ($qty === null || ! is_numeric($qty)) {
            return '0 KG';
        }
        $val = (float) $qty;
        if ($val >= 1000) {
            $mt = round($val / 1000, 2);

            return number_format($mt, 2).' MT';
        }

        return number_format($val, 0).' KG';
    }
}

if (! function_exists('formatRelativeDate')) {
    function formatRelativeDate($date): array
    {
        if (! $date) {
            return ['text' => 'No date', 'isOverdue' => false, 'isToday' => false];
        }
        $target = $date instanceof Carbon ? $date : Carbon::parse($date);
        $now = Carbon::today();
        $targetDay = $target->copy()->startOfDay();

        $diffDays = $now->diffInDays($targetDay, false);

        if ($diffDays == 0) {
            return ['text' => 'Today', 'isOverdue' => false, 'isToday' => true];
        }
        if ($diffDays == 1) {
            return ['text' => 'Tomorrow', 'isOverdue' => false, 'isToday' => false];
        }
        if ($diffDays == -1) {
            return ['text' => 'Yesterday (Overdue)', 'isOverdue' => true, 'isToday' => false];
        }
        if ($diffDays < -1) {
            return ['text' => abs($diffDays).'d overdue', 'isOverdue' => true, 'isToday' => false];
        }

        return ['text' => "In {$diffDays} days", 'isOverdue' => false, 'isToday' => false];
    }
}

if (! function_exists('getHealthBadge')) {
    function getHealthBadge(string $health): array
    {
        return match (strtoupper($health)) {
            'HEALTHY' => ['label' => 'Healthy', 'bg' => 'bg-emerald-50 text-emerald-700 border-emerald-200', 'dot' => 'bg-emerald-500'],
            'NEEDS_ATTENTION' => ['label' => 'Needs Attention', 'bg' => 'bg-amber-50 text-amber-700 border-amber-200', 'dot' => 'bg-amber-500'],
            'AT_RISK' => ['label' => 'At Risk', 'bg' => 'bg-rose-50 text-rose-700 border-rose-200', 'dot' => 'bg-rose-500'],
            default => ['label' => 'Dormant', 'bg' => 'bg-slate-50 text-slate-700 border-slate-200', 'dot' => 'bg-slate-400'],
        };
    }
}

if (! function_exists('getPriorityBadge')) {
    function getPriorityBadge(string $priority): array
    {
        return match (strtoupper($priority)) {
            'URGENT' => ['label' => 'Urgent', 'bg' => 'bg-red-100 text-red-800 border-red-200', 'color' => 'text-red-600'],
            'HIGH' => ['label' => 'High', 'bg' => 'bg-orange-100 text-orange-800 border-orange-200', 'color' => 'text-orange-600'],
            'MEDIUM' => ['label' => 'Medium', 'bg' => 'bg-blue-50 text-blue-700 border-blue-200', 'color' => 'text-blue-600'],
            default => ['label' => 'Low', 'bg' => 'bg-slate-100 text-slate-700 border-slate-200', 'color' => 'text-slate-500'],
        };
    }
}

if (! function_exists('appStorageDisk')) {
    /**
     * Resolve the active storage disk for private business documents/media (b2, s3, or local private).
     * Falls back safely to 'local' (storage/app/private) if cloud storage credentials are not yet configured.
     */
    function appStorageDisk(): string
    {
        $default = config('filesystems.default', 'local');
        if (in_array($default, ['b2', 's3'])) {
            $key = config("filesystems.disks.{$default}.key");
            if (! empty($key)) {
                return $default;
            }
        }

        return 'local';
    }
}

if (! function_exists('publicAssetStorageDisk')) {
    /**
     * Resolve the active storage disk for intentionally public assets (e.g., tenant logos).
     * Uses configured cloud disk (b2/s3) when active, otherwise falls back to 'public'.
     */
    function publicAssetStorageDisk(): string
    {
        $default = config('filesystems.default', 'local');
        if (in_array($default, ['b2', 's3'])) {
            $key = config("filesystems.disks.{$default}.key");
            if (! empty($key)) {
                return $default;
            }
        }

        return 'public';
    }
}

if (! function_exists('resolvePublicAssetStorageDisk')) {
    /**
     * Resolve storage disk exclusively for intentionally public assets (e.g., tenant logos).
     * Checks publicAssetStorageDisk() first, then legacy 'public' disk if primary is cloud.
     * Never reads confidential private 'local' storage and does not depend on legacy_public_fallback.
     */
    function resolvePublicAssetStorageDisk(?string $path = null): string
    {
        $primaryDisk = publicAssetStorageDisk();
        if (empty($path)) {
            return $primaryDisk;
        }

        try {
            if (Storage::disk($primaryDisk)->exists($path)) {
                return $primaryDisk;
            }
        } catch (Throwable $e) {
            // Ignore cloud connectivity issues and check public disk fallback if distinct
        }

        if ($primaryDisk !== 'public') {
            try {
                if (Storage::disk('public')->exists($path)) {
                    return 'public';
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }

        return $primaryDisk;
    }
}

if (! function_exists('resolveStorageDiskForFile')) {
    /**
     * Check active disk first; if file is not found, check private 'local' disk,
     * then optionally fall back to legacy 'public' disk when legacy_public_fallback is enabled.
     */
    function resolveStorageDiskForFile(?string $path): string
    {
        $primaryDisk = appStorageDisk();
        if (empty($path)) {
            return $primaryDisk;
        }

        try {
            if (Storage::disk($primaryDisk)->exists($path)) {
                return $primaryDisk;
            }
        } catch (Throwable $e) {
            // Cloud connectivity or config issue; try local disks
        }

        if ($primaryDisk !== 'local') {
            try {
                if (Storage::disk('local')->exists($path)) {
                    return 'local';
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }

        if ($primaryDisk !== 'public' && config('filesystems.legacy_public_fallback', true)) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    return 'public';
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }

        return $primaryDisk;
    }
}

if (! function_exists('sanitizeExcelCell')) {
    /**
     * Neutralize CSV/Excel formula injection on user-supplied string cells.
     */
    function sanitizeExcelCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        if (preg_match('/^\s*[=+\-@\t\r]/', $value) === 1) {
            return "'".$value;
        }

        return $value;
    }
}
