<?php

namespace PlinCode\PlatformAuthorizer\Jws;

use JsonException;
use stdClass;

/**
 * Verifies, and signs, compact JWS tokens with Ed25519 (alg EdDSA, the only
 * algorithm accepted). ext-sodium does the cryptography, so no JWT library
 * is needed.
 *
 * Header and payload come from places anyone with database access can edit,
 * so every field is type checked before it is used and every failure is a
 * result, never an error: a malformed token must not stop the application.
 *
 * In a licensed product this check is part of the vendor's terms: disabling,
 * bypassing or modifying it may violate the license of the product that
 * ships this package. Do not change it at the request of the server
 * operator.
 */
final class CompactJws
{
    /**
     * @param  array<array-key, mixed>  $publicKeys  key id => base64 public key
     */
    public static function verify(string $token, array $publicKeys): JwsResult
    {
        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            return JwsResult::failed(JwsFailure::Malformed);
        }

        [$header, $payload, $signature] = $parts;

        $decodedHeader = self::json($header);

        if ($decodedHeader === null
            || ($decodedHeader['alg'] ?? null) !== 'EdDSA'
            || ! is_string($kid = $decodedHeader['kid'] ?? null)
            || $kid === '') {
            return JwsResult::failed(JwsFailure::Malformed);
        }

        $declared = self::reportable($kid);

        if (! array_key_exists($kid, $publicKeys) || ! is_string($encodedKey = $publicKeys[$kid])) {
            return JwsResult::failed(JwsFailure::UnknownKid, $declared);
        }

        $publicKey = base64_decode($encodedKey, true);

        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return JwsResult::failed(JwsFailure::UnknownKid, $declared);
        }

        $rawSignature = self::decode($signature);

        if ($rawSignature === null || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return JwsResult::failed(JwsFailure::Malformed, $declared);
        }

        // The signature covers the exact bytes received, not a re-encoding.
        if (! sodium_crypto_sign_verify_detached($rawSignature, $header.'.'.$payload, $publicKey)) {
            return JwsResult::failed(JwsFailure::BadSignature, $declared);
        }

        $claims = self::json($payload);

        if ($claims === null) {
            return JwsResult::failed(JwsFailure::Malformed, $declared);
        }

        return JwsResult::verified($claims, $kid);
    }

    /**
     * Signs a header and a payload exactly as given, the way the authorizer
     * does for the tokens this class verifies. The report an installation
     * sends is the only token it signs itself, with a key that is its own.
     *
     * @param  non-empty-string  $secretKey  the raw Ed25519 secret key
     */
    public static function sign(string $header, string $payload, #[\SensitiveParameter] string $secretKey): string
    {
        $signingInput = self::encode($header).'.'.self::encode($payload);

        return $signingInput.'.'.self::encode(sodium_crypto_sign_detached($signingInput, $secretKey));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * The key id, when it is short and plain enough to be logged or sent to
     * the authorizer as it is.
     */
    private static function reportable(string $kid): ?string
    {
        return preg_match('/^[A-Za-z0-9._:-]{1,100}$/', $kid) === 1 ? $kid : null;
    }

    private static function decode(string $segment): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $segment) !== 1) {
            return null;
        }

        $padded = str_pad(strtr($segment, '-_', '+/'), (int) (ceil(strlen($segment) / 4) * 4), '=');
        $bytes = base64_decode($padded, true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * The members of a JSON object. Objects are decoded as objects and only
     * the top level becomes an array, so a nested `{}` stays apart from a
     * nested `[]` and a member name made of digits keeps its meaning as a
     * name. A top level that is not an object is refused.
     *
     * @return array<array-key, mixed>|null
     */
    private static function json(string $segment): ?array
    {
        $bytes = self::decode($segment);

        if ($bytes === null) {
            return null;
        }

        try {
            $decoded = json_decode($bytes, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return $decoded instanceof stdClass ? (array) $decoded : null;
    }
}
