<?php

declare(strict_types=1);

namespace App\Services\Financial\Mpesa;

use RuntimeException;

final class DarajaSecurityService
{
    /**
     * Resolves the B2C SecurityCredential.
     * In Sandbox or when no certificate is configured, uses standard test credentials.
     * In Production with a valid certificate, encrypts the initiator password using RSA PKCS#1 v1.5.
     */
    public function resolveSecurityCredential(): string
    {
        $certPath = config('mpesa.cert_path');
        $initiatorPassword = (string) config('mpesa.initiator_password');

        // Sandbox fallback or unconfigured certificate
        if (empty($certPath) || ! file_exists($certPath) || empty($initiatorPassword)) {
            return (string) config('mpesa.security_credential', 'testcredential');
        }

        $certContent = file_get_contents($certPath);
        if ($certContent === false) {
            throw new RuntimeException("Could not read Safaricom certificate from path: {$certPath}");
        }

        $publicKey = openssl_pkey_get_public($certContent);
        if ($publicKey === false) {
            throw new RuntimeException('Failed to load Safaricom public key from certificate.');
        }

        if (openssl_public_encrypt($initiatorPassword, $encrypted, $publicKey, OPENSSL_PKCS1_PADDING)) {
            return base64_encode($encrypted);
        }

        throw new RuntimeException('OpenSSL failed to encrypt M-Pesa initiator password with public key.');
    }

    /**
     * Resolves the full public HTTPS callback URL for Safaricom webhooks.
     */
    public function resolveCallbackUrl(string $path): string
    {
        $base = rtrim((string) config('mpesa.callback_base_url', config('app.url')), '/');
        $cleanPath = '/' . ltrim($path, '/');

        return $base . $cleanPath;
    }
}