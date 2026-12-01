<?php

namespace PlinCode\PlatformAuthorizer\Reports;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\DB;
use LogicException;
use PlinCode\PlatformAuthorizer\Jws\CompactJws;
use PlinCode\PlatformAuthorizer\Settings;

/**
 * The Ed25519 key pair this installation signs its integrity reports with.
 * It is generated the first time it is needed and kept in the database, one
 * row per installation slug: the public key in clear, the secret key
 * encrypted with the application key. A row written for another slug is
 * never read, so a database copied to a new installation gets a pair of its
 * own instead of silently signing as the old one.
 *
 * The secret key is never logged, printed or put in an exception message.
 * The customer owns the server and so owns this key too: a signature shows a
 * report comes from whoever holds it, which keeps strangers out and nothing
 * more.
 */
final class ReportKeyStore
{
    private const string TABLE = 'report_keys';

    private const string HEADER = '{"alg":"EdDSA","typ":"JWT"}';

    public function __construct(
        private readonly Settings $settings,
        private readonly StringEncrypter $encrypter,
    ) {}

    /**
     * The base64 public key, as it is enrolled on the authorizer.
     */
    public function publicKey(): string
    {
        return $this->load()->publicKey;
    }

    /**
     * Whether the authorizer holds this very key, as far as this
     * installation knows.
     */
    public function isEnrolled(): bool
    {
        return $this->load()->enrolled;
    }

    public function markEnrolled(): void
    {
        $this->load();

        DB::table(self::TABLE)->where('installation', $this->settings->installation)->update(['enrolled_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Forgets that the authorizer holds the key, so the next authorized
     * visit to the platform panel enrols it again.
     */
    public function markNotEnrolled(): void
    {
        DB::table(self::TABLE)->where('installation', $this->settings->installation)->update(['enrolled_at' => null, 'updated_at' => now()]);
    }

    /**
     * A compact JWS of the payload, signed with the secret key of the pair.
     */
    public function sign(string $payload): string
    {
        $secretKey = $this->load()->secretKey;

        try {
            return CompactJws::sign(self::HEADER, $payload, $secretKey);
        } finally {
            sodium_memzero($secretKey);
        }
    }

    private function load(): StoredReportKey
    {
        $row = $this->row();

        if ($row !== null) {
            $stored = $this->read($row);

            if ($stored !== null) {
                return $stored;
            }

            return $this->replace();
        }

        return $this->create();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(): ?array
    {
        $row = DB::table(self::TABLE)->where('installation', $this->settings->installation)->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Null when the row cannot be used: the secret does not decrypt (the
     * application key changed), is not a key, or does not belong to the
     * public key next to it.
     *
     * @param  array<string, mixed>  $row
     */
    private function read(array $row): ?StoredReportKey
    {
        try {
            $secretKey = base64_decode($this->encrypter->decryptString((string) $row['secret_key']), true);
        } catch (DecryptException) {
            return null;
        }

        $publicKey = base64_decode((string) $row['public_key'], true);

        if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            || $publicKey === false || sodium_crypto_sign_publickey_from_secretkey($secretKey) !== $publicKey) {
            return null;
        }

        return new StoredReportKey((string) $row['public_key'], $secretKey, ($row['enrolled_at'] ?? null) !== null);
    }

    /**
     * Writes a new pair for this slug. Two requests may get here together,
     * so the first insert stands and both go on with the pair it stored.
     */
    private function create(): StoredReportKey
    {
        DB::table(self::TABLE)->insertOrIgnore($this->newRow());

        $row = $this->row();

        return ($row === null ? null : $this->read($row)) ?? $this->replace();
    }

    /**
     * Puts a new pair where an unusable one was, not enrolled.
     */
    private function replace(): StoredReportKey
    {
        $row = $this->newRow();

        DB::table(self::TABLE)->where('installation', $this->settings->installation)->update([
            'public_key' => $row['public_key'],
            'secret_key' => $row['secret_key'],
            'enrolled_at' => null,
            'updated_at' => now(),
        ]);

        return $this->read($row) ?? throw new LogicException('A freshly generated report key cannot be read back.');
    }

    /**
     * @return array{installation: string, public_key: string, secret_key: string, enrolled_at: null, created_at: mixed, updated_at: mixed}
     */
    private function newRow(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $row = [
            'installation' => $this->settings->installation,
            'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret_key' => $this->encrypter->encryptString(base64_encode(sodium_crypto_sign_secretkey($pair))),
            'enrolled_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        sodium_memzero($pair);

        return $row;
    }
}
