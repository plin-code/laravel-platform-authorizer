<?php

namespace PlinCode\PlatformAuthorizer\Testing;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use LogicException;
use PHPUnit\Framework\Assert;
use PlinCode\PlatformAuthorizer\Assertions\Assertion;
use PlinCode\PlatformAuthorizer\Assertions\AssertionVerifier;
use PlinCode\PlatformAuthorizer\Jws\CompactJws;
use PlinCode\PlatformAuthorizer\Manifests\Manifest;
use PlinCode\PlatformAuthorizer\Manifests\ManifestCache;
use PlinCode\PlatformAuthorizer\Manifests\ManifestRepository;
use PlinCode\PlatformAuthorizer\Manifests\StoreOutcome;
use PlinCode\PlatformAuthorizer\PlatformAuthorization;
use PlinCode\PlatformAuthorizer\Reports\ReportKeyStore;
use PlinCode\PlatformAuthorizer\Settings;
use stdClass;

/**
 * Stands in for the vendor's authorizer in the tests of an application.
 *
 * It trusts a key pair derived from a fixed seed, adds its public half to the
 * configured keys, and answers the authorizer's HTTP endpoints with the same
 * rules as the real service: a flag write needs a genuine, unexpired
 * assertion as bearer and gets back a manifest signed with the next version.
 * It refuses to be installed anywhere but in a test run, so the well known
 * seed can never become a way into a real installation.
 */
final class FakeAuthorizer
{
    private int $version = 0;

    private ?string $latest = null;

    private int $writes = 0;

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private ?string $reportKey = null;

    private int $enrolments = 0;

    private ?int $reportStatus = null;

    private function __construct(private readonly Signer $signer) {}

    /**
     * Trusts the test key and starts answering for the configured
     * authorizer. Call it in the set up of a test, after the configuration
     * of the application is in place.
     */
    public static function install(): self
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('The fake authorizer can only be installed while running tests.');
        }

        $signer = new Signer;
        $keys = (array) config('platform-authorizer.keys');
        $keys[$signer->keyId()] = $signer->publicKey();
        config()->set('platform-authorizer.keys', $keys);

        $fake = new self($signer);
        $fake->answer();

        return $fake;
    }

    public function signer(): Signer
    {
        return $this->signer;
    }

    /**
     * Puts a valid authorization in the session, for the given user or, when
     * there is none, for a placeholder vendor address. Claims can be
     * overridden and another signer used, to build an authorization that
     * must be refused.
     *
     * @param  array<string, mixed>  $claims
     */
    public function grant(?Authenticatable $user = null, array $claims = [], ?Signer $signer = null): string
    {
        $settings = app(Settings::class);
        $now = now()->getTimestamp();

        $token = ($signer ?? $this->signer)->sign([
            'iss' => $settings->url,
            'aud' => $settings->installation,
            'prd' => $settings->product,
            'sub' => 'github:1001',
            'email' => self::emailOf($user) ?? 'vendor@example.test',
            'nonce' => bin2hex(random_bytes(32)),
            'iat' => $now,
            'exp' => $now + 3600,
            'jti' => bin2hex(random_bytes(16)),
            ...$claims,
        ]);

        $session = app('session.store');

        if (! $session->isStarted()) {
            $session->start();
        }

        app(PlatformAuthorization::class)->grant($token);

        return $token;
    }

    /**
     * Replaces the flags as if the authorizer had signed them, without
     * needing an authorization. Meant to put a test in a known state.
     *
     * @param  array<array-key, bool>  $flags
     *
     * @throws LogicException when the manifest built for the flags is refused
     */
    public function setFlags(array $flags): void
    {
        $previousVersion = $this->version;
        $token = $this->issue($flags);

        $outcome = app(ManifestRepository::class)->store($token);

        if ($outcome !== StoreOutcome::Stored) {
            $this->version = $previousVersion;

            throw new LogicException("The fake authorizer built a manifest the repository refused ({$outcome->value}), so the flags were not set.");
        }

        $this->latest = $token;

        $this->refresh();
    }

    /**
     * @return array<array-key, bool>
     */
    public function flags(): array
    {
        $payload = $this->latest === null ? null : CompactJws::verify($this->latest, [$this->signer->keyId() => $this->signer->publicKey()])->payload;

        return $payload === null ? [] : Manifest::fromPayload($payload)->flags ?? [];
    }

    /** The version of the latest manifest the authorizer issued, 0 when none. */
    public function version(): int
    {
        return $this->version;
    }

    /** How many flag writes the authorizer accepted. */
    public function writes(): int
    {
        return $this->writes;
    }

    /**
     * Enrols the report key of this installation on the fake authorizer
     * without a platform session, as if the vendor had opened the panel.
     * Meant to put a test in the state where reports can be sent.
     */
    public function enrollReportKey(): void
    {
        $store = app(ReportKeyStore::class);

        $this->reportKey = $store->publicKey();
        $store->markEnrolled();
    }

    /**
     * The base64 public key enrolled on the fake authorizer, null when none.
     */
    public function reportKey(): ?string
    {
        return $this->reportKey;
    }

    /** How many times the fake authorizer stored a report key. */
    public function reportKeyEnrolments(): int
    {
        return $this->enrolments;
    }

    public function assertReportKeyEnrolled(): void
    {
        Assert::assertNotNull($this->reportKey, 'No report key was enrolled on the fake authorizer.');
    }

    public function assertReportKeyNotEnrolled(): void
    {
        Assert::assertNull($this->reportKey, 'A report key was enrolled on the fake authorizer.');
    }

    /**
     * Makes the fake authorizer answer every report with this status,
     * whatever it holds. 409 is what a service without a report key says,
     * 401 what it says to a signature it does not accept.
     */
    public function refuseReports(int $status): void
    {
        $this->reportStatus = $status;
    }

    /** Goes back to checking reports for real. */
    public function acceptReports(): void
    {
        $this->reportStatus = null;
    }

    /**
     * The integrity reports the authorizer received and verified, oldest
     * first, each one as its decoded payload: `v`, `product`, `sent_at`,
     * `manifest_ver`, `facts`, `aud` and `ins`.
     *
     * @return list<array<string, mixed>>
     */
    public function reports(): array
    {
        return $this->reports;
    }

    /**
     * The facts of the latest integrity report, empty when none was sent.
     *
     * @return array<string, string>
     */
    public function reportFacts(): array
    {
        $facts = $this->reports === [] ? [] : $this->reports[array_key_last($this->reports)]['facts'];

        return is_array($facts) ? $facts : [];
    }

    /**
     * Asserts that an integrity report reached the authorizer. With a
     * callback, at least one report must satisfy it. The callback receives
     * the facts and the whole decoded report, and returns a boolean.
     *
     * @param  (Closure(array<string, string>, array<string, mixed>): bool)|null  $callback
     */
    public function assertReportSent(?Closure $callback = null): void
    {
        Assert::assertNotSame([], $this->reports, 'No integrity report was sent to the fake authorizer.');

        if ($callback === null) {
            return;
        }

        $matching = array_filter($this->reports, fn (array $report): bool => (bool) $callback(is_array($report['facts']) ? $report['facts'] : [], $report));

        Assert::assertNotSame([], $matching, 'No integrity report sent to the fake authorizer satisfied the callback.');
    }

    public function assertNoReportSent(): void
    {
        Assert::assertSame([], $this->reports, 'An integrity report was sent to the fake authorizer.');
    }

    private function answer(): void
    {
        $base = rtrim((string) config('platform-authorizer.url'), '/');
        $installation = (string) config('platform-authorizer.installation');

        Http::fake([
            $base.'/v1/flags/'.$installation => fn () => $this->latest === null
                ? Http::response(['error' => 'not_found'], 404)
                : Http::response(['manifest' => $this->latest]),
            $base.'/v1/flags' => fn (Request $request) => $this->write($request),
            $base.'/v1/reports/'.rawurlencode($installation) => fn (Request $request) => $this->receiveReport($request),
            $base.'/v1/installations/'.rawurlencode($installation).'/report-key' => fn (Request $request) => $this->receiveReportKey($request),
        ]);
    }

    /**
     * The refusal the real service gives a call whose bearer is not a
     * genuine, unexpired assertion, or null when the bearer is good.
     */
    private function refuseBearer(Request $request): mixed
    {
        $bearer = $request->header('Authorization')[0] ?? '';
        $token = str_starts_with($bearer, 'Bearer ') ? substr($bearer, 7) : '';

        $payload = CompactJws::verify($token, [$this->signer->keyId() => $this->signer->publicKey()])->payload;
        $assertion = $payload === null ? null : Assertion::fromPayload($payload);

        if ($assertion === null) {
            return Http::response(['error' => 'invalid'], 401);
        }

        if (now()->getTimestamp() > $assertion->expiresAt + AssertionVerifier::LEEWAY_SECONDS) {
            return Http::response(['error' => 'expired'], 401);
        }

        return null;
    }

    private function write(Request $request): mixed
    {
        $refusal = $this->refuseBearer($request);

        if ($refusal !== null) {
            return $refusal;
        }

        $this->latest = $this->issue($request['flags']);
        $this->writes++;

        return Http::response(['manifest' => $this->latest]);
    }

    /**
     * Stores the report key like the authorizer: it needs a genuine
     * assertion as bearer and the base64 of a 32 byte public key.
     */
    private function receiveReportKey(Request $request): mixed
    {
        $refusal = $this->refuseBearer($request);

        if ($refusal !== null) {
            return $refusal;
        }

        $publicKey = $request['public_key'] ?? null;
        $raw = is_string($publicKey) ? base64_decode($publicKey, true) : false;

        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return Http::response(['error' => 'malformed'], 400);
        }

        $this->reportKey = $publicKey;
        $this->enrolments++;

        return Http::response('', 204);
    }

    /**
     * Answers a report like the authorizer: 409 without an enrolled key, 401
     * for a signature that does not verify with it, 400 for anything
     * malformed, for another audience or installation and for a `sent_at`
     * more than 15 minutes away, otherwise 204.
     */
    private function receiveReport(Request $request): mixed
    {
        if ($this->reportStatus !== null) {
            return Http::response('', $this->reportStatus);
        }

        if ($this->reportKey === null) {
            return Http::response(['error' => 'no_report_key'], 409);
        }

        $parts = explode('.', $request->body());
        $publicKey = base64_decode($this->reportKey, true);

        if (count($parts) !== 3 || ! str_starts_with($request->header('Content-Type')[0] ?? '', 'application/jose') || $publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return Http::response(['error' => 'malformed'], 400);
        }

        $signature = self::decode($parts[2]);

        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $parts[0].'.'.$parts[1], $publicKey)) {
            return Http::response(['error' => 'invalid'], 401);
        }

        $header = json_decode((string) self::decode($parts[0]), true);
        $report = json_decode((string) self::decode($parts[1]), true);

        if ($header !== ['alg' => 'EdDSA', 'typ' => 'JWT'] || ! is_array($report) || ! is_array($report['facts'] ?? null)
            || ($report['aud'] ?? null) !== rtrim((string) config('platform-authorizer.url'), '/')
            || ($report['ins'] ?? null) !== config('platform-authorizer.installation')
            || ! is_int($report['sent_at'] ?? null) || abs(now()->getTimestamp() - $report['sent_at']) > 900) {
            return Http::response(['error' => 'malformed'], 400);
        }

        $this->reports[] = $report;

        return Http::response('', 204);
    }

    private static function decode(string $segment): ?string
    {
        $bytes = base64_decode(strtr($segment, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * The flags are always signed as a JSON object, whatever their names.
     *
     * @param  array<array-key, bool>|stdClass  $flags
     */
    private function issue(array|stdClass $flags): string
    {
        return $this->signer->sign([
            'aud' => config('platform-authorizer.installation'),
            'prd' => config('platform-authorizer.product'),
            'ver' => ++$this->version,
            'iat' => now()->getTimestamp(),
            'flags' => (object) $flags,
        ]);
    }

    private function refresh(): void
    {
        app(ManifestCache::class)->flush();

        if (class_exists(Feature::class)) {
            Feature::flushCache();
        }
    }

    private static function emailOf(?Authenticatable $user): ?string
    {
        $email = $user instanceof CanResetPassword ? $user->getEmailForPasswordReset() : data_get($user, 'email');

        return is_string($email) && $email !== '' ? $email : null;
    }
}
