<?php

$rawProxies = env('TRUSTED_PROXIES', '');

if (is_string($rawProxies)) {
    $trimmed = trim($rawProxies);

    if ($trimmed === '*' || $trimmed === '**') {
        $proxies = '*';
    } elseif ($trimmed === '') {
        $proxies = [];
    } else {
        $proxies = array_values(array_filter(array_map('trim', explode(',', $trimmed))));
    }
} elseif (is_array($rawProxies)) {
    $proxies = array_values(array_filter(array_map('trim', $rawProxies)));
} else {
    $proxies = [];
}

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Proxy IP Addresses / CIDRs
    |--------------------------------------------------------------------------
    |
    | Fail-closed default: empty array trusts NO proxy headers so direct clients
    | cannot spoof X-Forwarded-For, X-Forwarded-Host, or X-Forwarded-Proto.
    | Set TRUSTED_PROXIES to comma-separated proxy IPs/CIDRs (or explicit '*'
    | only behind managed PaaS proxies with no static ingress CIDR).
    |
    */
    'proxies' => $proxies,
];
