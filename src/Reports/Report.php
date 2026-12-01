<?php

namespace PlinCode\PlatformAuthorizer\Reports;

/**
 * An integrity report ready to be sent: the JSON body exactly as it goes on
 * the wire, and the facts it holds.
 */
final readonly class Report
{
    /**
     * @param  array<string, string>  $facts
     */
    public function __construct(
        public string $body,
        public array $facts,
        public ?int $manifestVersion,
    ) {}
}
