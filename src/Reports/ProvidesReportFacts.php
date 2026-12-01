<?php

namespace PlinCode\PlatformAuthorizer\Reports;

/**
 * Adds facts about the application to the integrity report, so the vendor
 * can notice when something outside this package changed, for instance the
 * checksum of a file that matters to the licence.
 *
 * Register the class under `report.facts` in the configuration. It is
 * resolved from the container each time a report is built.
 *
 * A report must never carry personal data: no names, emails, addresses,
 * tokens, identifiers of people or contents of customer records. Return
 * hashes, counts, versions and booleans only. The facts are sent to the
 * vendor in clear text, and the vendor compares them with the previous
 * report without interpreting them.
 *
 * A key is dropped, with a warning that names it, when it starts with `pkg.`
 * (reserved for the package), does not match `^[a-z0-9][a-z0-9._-]{0,63}$`,
 * repeats a key already in the report, or when its value is not a string of
 * at most 256 bytes. The report holds at most 64 facts and 8 KB in all, and
 * the facts of the package come first. A provider that throws is skipped.
 */
interface ProvidesReportFacts
{
    /**
     * @return array<string, string>
     */
    public function facts(): array;
}
