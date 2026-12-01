<?php

namespace PlinCode\PlatformAuthorizer\Reports;

use SensitiveParameter;

/**
 * The key pair of the installation as read from the database, with the
 * secret key already decrypted. It lives for the length of one operation and
 * is never given to anything that logs.
 */
final readonly class StoredReportKey
{
    /**
     * @param  non-empty-string  $secretKey  the raw Ed25519 secret key
     */
    public function __construct(
        public string $publicKey,
        #[SensitiveParameter] public string $secretKey,
        public bool $enrolled,
    ) {}
}
