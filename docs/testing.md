# Testing your application

[Back to the README](../README.md)

`PlinCode\PlatformAuthorizer\Testing\FakeAuthorizer` replaces the authorizer in the tests of an application. It refuses to run anywhere but in a test run (it throws a `LogicException` otherwise), so its well known test key can never open a real installation.

```php
use PlinCode\PlatformAuthorizer\Testing\FakeAuthorizer;

$authorizer = FakeAuthorizer::install();     // trusts the test key, fakes the HTTP endpoints
$authorizer->grant($user);                   // a valid authorization in the session, for this user
$authorizer->setFlags(['check-in' => true]); // a known flag state, no authorization needed
```

* `install(): self` adds the test public key to `keys` and fakes the `/v1/flags`, `/v1/reports` and report key endpoints of the configured `url` with `Http::fake()`. Call it once the configuration of the application is in place (`url`, `product`, `installation`).
* `grant(?Authenticatable $user = null, array $claims = [], ?Signer $signer = null): string` puts an assertion in the session and returns it. Without a user the assertion carries `vendor@example.test`. Override claims or the signer to build one that must be refused.
* `setFlags(array $flags): void` stores a manifest with these flags, as if the authorizer had signed them.
* `flags(): array`, `version(): int` and `writes(): int` describe what the fake authorizer did: the flags of the latest manifest, its version (0 when none) and how many flag writes it accepted.
* `enrollReportKey(): void` enrols the report key of the installation on the fake without a platform session, as the vendor opening the panel would. The command `platform-authorizer:report` sends nothing until the key is enrolled, so call this first in a test that expects a report. A test that wants the real path calls `grant($user)` and then makes a request to a protected route, or `grant()` followed by `app(ReportKeyEnrolment::class)->enrollIfNeeded()`.
* `reportKey(): ?string`, `reportKeyEnrolments(): int`, `assertReportKeyEnrolled(): void` and `assertReportKeyNotEnrolled(): void` describe the key the fake holds: its base64 public key (null when none), how many times it was stored, and the two assertions.
* `reports(): array` and `reportFacts(): array` describe the [integrity reports](integrity-report.md) the fake received and verified. The first is every report as its decoded payload (`v`, `product`, `sent_at`, `manifest_ver`, `facts`, `aud` and `ins`), oldest first. The second is the facts of the latest report, empty when there is none.
* `assertReportSent(?Closure $callback = null): void` fails unless at least one report was received. With a callback, at least one report must satisfy it: it receives the facts and the whole decoded payload and returns a boolean.
* `assertNoReportSent(): void` fails when a report was received.
* `refuseReports(int $status): void` makes the fake answer every report with that status, for instance 409 (no key enrolled on the service) or 401 (signature refused), and `acceptReports(): void` goes back to checking them.
* `signer(): Signer` gives access to the test key pair for anything else that needs a signed token.

The fake answers flag writes with the same rules as the real service for the bearer: a missing or invalid assertion gets `401 invalid`, an expired one `401 expired`. It does not model revoked identities or deactivated installations.

The fake answers a report like the real service: 409 while no key is enrolled, 401 when the signature does not verify with the enrolled key, 400 when the token is malformed, is for another `aud` or `ins`, or has a `sent_at` more than 15 minutes off, and 204 otherwise. It stores a report key like the service does too: it needs a genuine, unexpired assertion as bearer and answers 401 otherwise. A test that checks the facts of your own class:

```php
$authorizer = FakeAuthorizer::install();
$authorizer->enrollReportKey();
config()->set('platform-authorizer.report.facts', [ShopFacts::class]);

$this->artisan('platform-authorizer:report')->assertExitCode(0);

$authorizer->assertReportSent(fn (array $facts): bool => isset($facts['shop.licence_gate']));
```

A test that checks a refusal:

```php
$authorizer = FakeAuthorizer::install();
$authorizer->grant($user, ['aud' => 'another-installation']);

$this->actingAs($user)->get('/platform')->assertForbidden();
```

See [Protocol](protocol.md) for the claims that can be overridden.
