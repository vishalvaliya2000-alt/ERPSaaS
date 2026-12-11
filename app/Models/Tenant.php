<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'tagline',
        'logo_url',
        'industry',
        'currency_code',
        'currency_symbol',
        'tax_id_label',
        'tax_id_number',
        'pan_number',
        'iec_code',
        'lut_arn',
        'fssai_number',
        'email',
        'phone',
        'website',
        'address_line',
        'city',
        'state',
        'pincode',
        'country',
        'bank_name',
        'bank_account_number',
        'bank_ifsc_code',
        'bank_swift_code',
        'bank_branch',
        'invoice_prefix',
        'quotation_prefix',
        'po_prefix',
        'shipment_prefix',
        'plan',
        'is_active',
        'settings',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'settings' => 'array',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_user')
            ->withPivot('role', 'is_default')
            ->withTimestamps();
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function salesOrders(): HasMany
    {
        return $this->hasMany(SalesOrder::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(CommercialShipment::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function isExportCompany(): bool
    {
        return ! empty($this->iec_code) || in_array($this->currency_code, ['USD', 'EUR', 'GBP', 'AED']);
    }

    public function getFullAddressAttribute(): string
    {
        $parts = array_filter([$this->address_line, $this->city, $this->state, $this->pincode, $this->country]);

        return implode(', ', $parts);
    }

    /**
     * Extract a safe relative 'logos/...' storage key from a stored local 'storage/logos/...' path
     * or remote S3/B2/CDN logo URL. Rejects empty, traversal, and non-logo paths.
     */
    public static function extractLogoStorageKey(?string $logoUrl, ?string $disk = null): ?string
    {
        $raw = trim((string) $logoUrl);
        if ($raw === '' || str_contains($raw, "\0") || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            return null;
        }

        $targetDisk = $disk ?: (function_exists('publicAssetStorageDisk') ? publicAssetStorageDisk() : 'public');
        $candidate = null;

        if (preg_match('#^(?:https?:)?//#i', $raw)) {
            $diskUrl = rtrim((string) config("filesystems.disks.{$targetDisk}.url", ''), '/');
            if ($diskUrl !== '' && str_starts_with($raw, $diskUrl.'/')) {
                $candidate = substr($raw, strlen($diskUrl) + 1);
            } else {
                $parsedPath = parse_url($raw, PHP_URL_PATH);
                if (! is_string($parsedPath) || $parsedPath === '') {
                    return null;
                }

                $path = ltrim($parsedPath, '/');
                if (str_starts_with($path, 'storage/')) {
                    $path = substr($path, strlen('storage/'));
                }

                foreach (array_unique([$targetDisk, 'b2', 's3']) as $cloudDisk) {
                    $bucket = trim((string) config("filesystems.disks.{$cloudDisk}.bucket", ''), '/');
                    if ($bucket !== '' && str_starts_with($path, $bucket.'/')) {
                        $path = substr($path, strlen($bucket) + 1);
                        break;
                    }
                }

                if (! str_starts_with($path, 'logos/') && preg_match('#(?:^|/)(logos/[^?#]+)$#', $path, $matches)) {
                    $path = $matches[1];
                }

                $candidate = $path;
            }
        } else {
            $path = ltrim($raw, '/');
            if (str_starts_with($path, 'storage/')) {
                $path = substr($path, strlen('storage/'));
            }
            $candidate = $path;
        }

        $candidate = ltrim(str_replace('\\', '/', (string) $candidate), '/');
        $candidate = strtok($candidate, '?#') ?: '';

        if ($candidate === '' || preg_match('#(^|/)\.\.(?:/|$)#', $candidate)) {
            return null;
        }

        if (! str_starts_with($candidate, 'logos/') || strlen($candidate) <= strlen('logos/')) {
            return null;
        }

        return $candidate;
    }

    /**
     * Resolve tenant branding URL through the dedicated logo delivery route regardless of whether
     * logo_url stores a legacy 'storage/logos/...' path or a remote B2/S3 URL.
     */
    public function getResolvedLogoUrlAttribute(): ?string
    {
        if (! $this->exists || ! $this->id) {
            return null;
        }

        $key = self::extractLogoStorageKey($this->logo_url);
        if ($key === null) {
            return null;
        }

        return route('tenants.logo', ['tenant' => $this->id]);
    }
}
