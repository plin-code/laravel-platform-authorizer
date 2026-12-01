# Changelog

All notable changes to `laravel-platform-authorizer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Unreleased

### Added

* `platform-authorizer:report`, scheduled hourly at minute 30, sends the authorizer an integrity report: hashes of the package source, the keys and the settings that decide the checks, the state of the stored manifest and a few more facts. The report is signed (Ed25519) with a key pair the installation generates and keeps in the new `report_keys` table, so publish and run the migrations again. The public key is enrolled on the authorizer under the assertion of the vendor, right after the callback and on the first authorized request otherwise. Applications add facts of their own by listing classes that implement `ProvidesReportFacts` under `report.facts`. `--dry-run` prints the facts without sending them. The customer owns the server and the key, so whoever owns the code can still forge a report, see `docs/integrity-report.md`.
* `FakeAuthorizer` answers the report and report key routes, verifies the signature, and offers `enrollReportKey()`, `reports()`, `reportFacts()`, `reportKey()`, `reportKeyEnrolments()`, `assertReportSent()`, `assertNoReportSent()`, `assertReportKeyEnrolled()`, `assertReportKeyNotEnrolled()`, `refuseReports()` and `acceptReports()`.
* `CompactJws::sign()`, the signing counterpart of `CompactJws::verify()`.

### Fixed

* The tests of protected components build snapshots that pass the route check added in Livewire 4.4.9, so they reach the guard on the component again, and a new test asserts that a snapshot whose page and route disagree is not served. The guard itself is unchanged and answers the same on every supported version.
* `platform-authorizer:sync-flags` declares the configuration error it catches, which static analysis could not see through the container.

## 0.1.0 - 2026-10-01

First public release.

### Added

* Remote authorization of a vendor panel: a round trip through the vendor's authorizer ends with a signed assertion (Ed25519, one hour), verified on every request against installation, product and the logged in user.
* `RequirePlatformAuthorization` middleware and `PlatformAuthorization` facade, with a refusal page in English and Italian.
* Livewire support: 403 without authorization, a configurable grace period and `expired_status` (419 or 403) after expiry, protected component namespaces.
* Signed feature flags through a Pennant driver: reads verify the stored manifest, writes go through the authorizer, `platform-authorizer:sync-flags` runs hourly.
* Key rotation with several public keys in the configuration.
* `AssertionRejected` event and log lines with the specific refusal reason, never with tokens or emails.
* `FakeAuthorizer` for application tests.
