<?php

namespace PlinCode\PlatformAuthorizer\Reports;

/**
 * An integrity report ready to be signed: the JSON payload exactly as it
 * goes on the wire, and the facts it holds.
 */
final readonly class Report
{
    /**
     * @param  array<string, string>  $facts
     */
    public function __construct(
        public string $payload,
        public array $facts,
        public ?int $manifestVersion,
    ) {}
}
