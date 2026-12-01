<?php

namespace PlinCode\PlatformAuthorizer\Exceptions;

use RuntimeException;

/**
 * The authorizer answered a report with a refusal that concerns the key it
 * was signed with: no key enrolled (409) or a signature it does not accept
 * (401). The installation has to enrol its key again.
 */
class ReportKeyRefusedException extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('The authorizer did not accept the report key.');
    }
}
