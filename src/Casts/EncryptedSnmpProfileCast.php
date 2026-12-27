<?php

declare(strict_types=1);

namespace BadRush\Proxy\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Encrypts sensitive SNMP credentials (`community`, `auth_pass`, `priv_pass`)
 * inside `proxy_device_maps.snmp_profile` JSON while keeping non-sensitive
 * metadata queryable and maintaining backward-compatible reads of legacy plaintext rows.
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
final class EncryptedSnmpProfileCast implements CastsAttributes
{
    public const ENCRYPTED_PREFIX = 'enc:';

    /**
     * @var list<string>
     */
    public const SENSITIVE_CREDENTIAL_KEYS = [
        'community',
        'auth_pass',
        'priv_pass',
    ];

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_array($value)
            ? $value
            : (is_string($value) && $value !== '' ? json_decode($value, true) : null);

        if (! is_array($decoded)) {
            return null;
        }

        if (isset($decoded['credentials']) && is_array($decoded['credentials'])) {
            foreach (self::SENSITIVE_CREDENTIAL_KEYS as $credKey) {
                $raw = $decoded['credentials'][$credKey] ?? null;
                if (! is_string($raw) || ! str_starts_with($raw, self::ENCRYPTED_PREFIX)) {
                    continue;
                }

                $ciphertext = substr($raw, strlen(self::ENCRYPTED_PREFIX));
                try {
                    $decoded['credentials'][$credKey] = Crypt::decryptString($ciphertext);
                } catch (DecryptException) {
                    $decoded['credentials'][$credKey] = '';
                }
            }
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $data = is_array($value)
            ? $value
            : (is_string($value) && $value !== '' ? json_decode($value, true) : null);

        if (! is_array($data)) {
            return null;
        }

        if (isset($data['credentials']) && is_array($data['credentials'])) {
            foreach (self::SENSITIVE_CREDENTIAL_KEYS as $credKey) {
                $plain = $data['credentials'][$credKey] ?? null;
                if (! is_string($plain) || $plain === '' || str_starts_with($plain, self::ENCRYPTED_PREFIX)) {
                    continue;
                }

                $data['credentials'][$credKey] = self::ENCRYPTED_PREFIX.Crypt::encryptString($plain);
            }
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
