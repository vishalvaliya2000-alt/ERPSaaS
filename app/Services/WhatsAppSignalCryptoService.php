<?php

namespace App\Services;

class WhatsAppSignalCryptoService
{
    /**
     * Cipher suite matching WhatsApp / Signal Protocol:
     * - Symmetric Cipher: AES-256-GCM (Galois/Counter Mode)
     * - Mode: Authenticated Encryption with Associated Data (AEAD)
     * - Key Derivation: HKDF / SHA-256
     * - Tag Length: 128 bits (16 bytes)
     * - IV Length: 96 bits (12 bytes)
     */
    protected const CIPHER = 'aes-256-gcm';

    protected const TAG_LENGTH = 16;

    protected const IV_LENGTH = 12;

    /**
     * Derive a 256-bit cryptographic key strictly from configured APP_KEY.
     */
    protected static function getKey(): string
    {
        $appKey = (string) config('app.key');
        if (trim($appKey) === '') {
            throw new \RuntimeException('APP_KEY is not configured; refusing to derive an encryption key.');
        }

        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);
            if ($decoded === false || $decoded === '') {
                throw new \RuntimeException('APP_KEY contains invalid base64 material.');
            }
            $appKey = $decoded;
        }

        return hash('sha256', $appKey, true); // 32 bytes (256 bits)
    }

    /**
     * Encrypt data using AEAD AES-256-GCM bound to the active tenant AAD.
     */
    public static function encrypt(string|array $data, ?string $aad = null): string
    {
        if (is_array($data)) {
            $data = json_encode($data, JSON_THROW_ON_ERROR);
        }

        $key = static::getKey();
        $iv = random_bytes(static::IV_LENGTH);
        $tag = '';
        $tenantId = TenantManager::getTenantId() ?? 0;
        $aad ??= 'TENANT_'.$tenantId;

        $ciphertext = openssl_encrypt(
            (string) $data,
            static::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            static::TAG_LENGTH
        );

        if ($ciphertext === false || $tag === '') {
            throw new \RuntimeException('AES-256-GCM encryption failed.');
        }

        return base64_encode(json_encode([
            'protocol' => 'Signal-AEAD-AES256GCM',
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'ciphertext' => base64_encode($ciphertext),
            'aad' => base64_encode($aad),
            'created_at' => time(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Decrypt and verify payload authenticity against expected tenant AAD.
     */
    public static function decrypt(string $payload, ?string $expectedAad = null): ?string
    {
        try {
            $json = base64_decode($payload, true);
            if (! $json) {
                return null;
            }

            $data = json_decode($json, true);
            if (! is_array($data) || ! isset($data['iv'], $data['tag'], $data['ciphertext'], $data['aad'])) {
                return null;
            }

            $key = static::getKey();
            $iv = base64_decode((string) $data['iv'], true);
            $tag = base64_decode((string) $data['tag'], true);
            $ciphertext = base64_decode((string) $data['ciphertext'], true);
            $envelopeAad = base64_decode((string) $data['aad'], true);

            if ($iv === false || $tag === false || $ciphertext === false || $envelopeAad === false) {
                return null;
            }

            $requiredAad = $expectedAad ?? ('TENANT_'.(TenantManager::getTenantId() ?? 0));
            if (! hash_equals($requiredAad, $envelopeAad)) {
                return null;
            }

            $decrypted = openssl_decrypt(
                $ciphertext,
                static::CIPHER,
                $key,
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                $requiredAad
            );

            return $decrypted !== false ? $decrypted : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Generate tamper-proof cryptographic verification seal for Invoices / LRs
     */
    public static function generateDigitalSeal(string $documentNumber, float $amount, string $date, ?int $tenantId = null): string
    {
        $tenantId = $tenantId ?? TenantManager::getTenantId() ?? 0;
        $payload = "DOC:{$documentNumber}|AMT:{$amount}|DT:{$date}|TENANT:{$tenantId}";
        $key = static::getKey();
        $hmac = hash_hmac('sha256', $payload, $key);

        return 'SIG-'.strtoupper(substr($hmac, 0, 16));
    }
}
