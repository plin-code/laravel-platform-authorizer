<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PlinCode\PlatformAuthorizer\PlatformAuthorization;
use PlinCode\PlatformAuthorizer\Reports\ReportKeyStore;
use PlinCode\PlatformAuthorizer\Testing\FakeAuthorizer;
use PlinCode\PlatformAuthorizer\Testing\Signer;

const ENROLMENT_URL = 'https://auth.example.test/v1/installations/mizuno-acme/report-key';

beforeEach(function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_790_000_000));
    $this->signer = new Signer;
    config()->set('platform-authorizer', configFor($this->signer, ['home' => '/platform']));
    $this->user = new GenericUser(['id' => 1, 'email' => 'vendor@example.test']);
    $this->store = app(ReportKeyStore::class);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        // Deprecation notices of the vendor libraries are not what is logged on purpose.
        if (str_contains($event->message, 'is deprecated')) {
            return;
        }

        $this->logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });
});

afterEach(fn () => Carbon::setTestNow());

function reportKeyRow(string $installation = 'mizuno-acme'): object
{
    return DB::table('report_keys')->where('installation', $installation)->first();
}

/** The secret key as it is stored, decrypted, for tests that must prove it never leaks. */
function storedSecret(): string
{
    return (string) base64_decode(Crypt::decryptString(reportKeyRow()->secret_key));
}

/** A visit to the protected page with a valid authorization in the session. */
function visitPanel(): void
{
    test()->actingAs(test()->user)
        ->withSession([PlatformAuthorization::SESSION_ASSERTION => test()->signer->sign(assertionClaims())])
        ->get('/probe')
        ->assertOk();
}

function returnFromAuthorizer()
{
    return test()->actingAs(test()->user)
        ->withSession([PlatformAuthorization::SESSION_NONCE => TEST_NONCE])
        ->get(route('platform-authorizer.callback', ['assertion' => test()->signer->sign(assertionClaims())]));
}

it('generates the pair when it is first needed and keeps using it', function () {
    expect(DB::table('report_keys')->count())->toBe(0);

    $publicKey = $this->store->publicKey();

    expect(strlen((string) base64_decode($publicKey, true)))->toBe(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)
        ->and($this->store->publicKey())->toBe($publicKey)
        ->and(app(ReportKeyStore::class)->publicKey())->toBe($publicKey)
        ->and(DB::table('report_keys')->count())->toBe(1)
        ->and(reportKeyRow()->installation)->toBe('mizuno-acme')
        ->and(reportKeyRow()->enrolled_at)->toBeNull()
        ->and($this->store->isEnrolled())->toBeFalse();
});

it('records that the pair is enrolled, and that it no longer is', function () {
    $this->store->markEnrolled();

    expect($this->store->isEnrolled())->toBeTrue()
        ->and(reportKeyRow()->enrolled_at)->not->toBeNull();

    $this->store->markNotEnrolled();

    expect($this->store->isEnrolled())->toBeFalse();
});

it('signs with the secret key of the pair', function () {
    [$header, $payload, $signature] = explode('.', $this->store->sign('{"v":1}'));

    expect(base64UrlDecode($header))->toBe('{"alg":"EdDSA","typ":"JWT"}')
        ->and(base64UrlDecode($payload))->toBe('{"v":1}')
        ->and(sodium_crypto_sign_verify_detached(base64UrlDecode($signature), $header.'.'.$payload, (string) base64_decode($this->store->publicKey())))->toBeTrue();
});

it('keeps the secret key encrypted, and out of the logs and the output', function () {
    $this->store->markEnrolled();
    $secret = storedSecret();
    $stored = reportKeyRow()->secret_key;

    expect(strlen($secret))->toBe(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)
        ->and($stored)->not->toContain(base64_encode($secret))
        ->and($stored)->not->toContain(bin2hex($secret));

    // A report, a refused report and a dry run, the three ways the command talks.
    $this->answer = fn () => Http::response('', 204);
    Http::fake([REPORT_URL => fn () => ($this->answer)()]);
    Artisan::call('platform-authorizer:report');
    $output = Artisan::output();
    $this->answer = fn () => Http::response('', 409);
    $this->store->markEnrolled();
    Artisan::call('platform-authorizer:report');
    $output .= Artisan::output();
    Artisan::call('platform-authorizer:report', ['--dry-run' => true]);
    $output .= Artisan::output();

    $everything = $output.json_encode($this->logged);

    expect($this->logged)->not->toBeEmpty()
        ->and($everything)->not->toContain(base64_encode($secret))
        ->and($everything)->not->toContain(bin2hex($secret))
        ->and($everything)->not->toContain(rtrim(strtr(base64_encode($secret), '+/', '-_'), '='))
        ->and($everything)->not->toContain($stored);
});

it('makes a new pair, not enrolled, when the secret cannot be decrypted', function (string $damage) {
    $original = $this->store->publicKey();
    $this->store->markEnrolled();

    $damage === 'application key changed'
        ? DB::table('report_keys')->update(['secret_key' => Crypt::encryptString('x')])
        : DB::table('report_keys')->update(['secret_key' => 'not an encrypted payload']);

    $regenerated = $this->store->publicKey();

    expect($regenerated)->not->toBe($original)
        ->and($this->store->isEnrolled())->toBeFalse()
        ->and(DB::table('report_keys')->count())->toBe(1)
        ->and(strlen(storedSecret()))->toBe(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES)
        ->and($this->store->publicKey())->toBe($regenerated);
})->with(['application key changed', 'secret that is no longer valid']);

it('makes a new pair when the public key does not belong to the secret', function () {
    $original = $this->store->publicKey();
    DB::table('report_keys')->update(['public_key' => (new Signer('somebody-else'))->publicKey()]);

    expect($this->store->publicKey())->not->toBe($original);
});

it('ignores the pair of another installation slug', function () {
    DB::table('report_keys')->insert([
        'installation' => 'mizuno-old',
        'public_key' => 'another-public-key',
        'secret_key' => 'another-secret',
        'enrolled_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $publicKey = $this->store->publicKey();

    expect($publicKey)->not->toBe('another-public-key')
        ->and($this->store->isEnrolled())->toBeFalse()
        ->and(DB::table('report_keys')->count())->toBe(2)
        ->and(reportKeyRow('mizuno-old')->public_key)->toBe('another-public-key')
        ->and(reportKeyRow('mizuno-old')->secret_key)->toBe('another-secret');

    config()->set('platform-authorizer.installation', 'mizuno-new');
    $moved = app(ReportKeyStore::class);

    expect($moved->publicKey())->not->toBe($publicKey)
        ->and($moved->isEnrolled())->toBeFalse()
        ->and(DB::table('report_keys')->count())->toBe(3);
});

describe('enrolment', function () {
    beforeEach(function () {
        $this->fake = FakeAuthorizer::install();
    });

    it('enrols right after the vendor comes back from the authorizer, sending the assertion as bearer', function () {
        returnFromAuthorizer()->assertRedirect('/platform');

        expect($this->fake->reportKey())->toBe($this->store->publicKey())
            ->and($this->fake->reportKeyEnrolments())->toBe(1)
            ->and($this->store->isEnrolled())->toBeTrue()
            ->and(reportKeyRow()->enrolled_at)->not->toBeNull();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === ENROLMENT_URL
            && $request->hasHeader('Authorization', 'Bearer '.$this->signer->sign(assertionClaims()))
            && $request->data() === ['public_key' => $this->store->publicKey()]);
    });

    it('enrols once for a pair, however many times the vendor comes and goes', function () {
        returnFromAuthorizer();
        returnFromAuthorizer();
        visitPanel();
        visitPanel();

        expect($this->fake->reportKeyEnrolments())->toBe(1);
    });

    it('enrols on the first authorized request when the pair is not enrolled yet', function () {
        $this->store->publicKey();

        visitPanel();

        expect($this->fake->reportKeyEnrolments())->toBe(1)
            ->and($this->store->isEnrolled())->toBeTrue();

        visitPanel();

        expect($this->fake->reportKeyEnrolments())->toBe(1);
    });

    it('enrols again when the report was refused and the pair forgotten', function () {
        visitPanel();
        $this->store->markNotEnrolled();
        visitPanel();

        expect($this->fake->reportKeyEnrolments())->toBe(2);
    });

    it('does not ask the authorizer without an authorization', function () {
        $this->actingAs($this->user)->get('/probe')->assertRedirect(route('platform-authorizer.redirect'));

        $this->fake->assertReportKeyNotEnrolled();
        expect($this->fake->reportKeyEnrolments())->toBe(0)
            ->and(DB::table('report_keys')->count())->toBe(0);
    });

    it('sends a report once the pair is enrolled', function () {
        visitPanel();

        $this->artisan('platform-authorizer:report')->assertExitCode(0);

        $this->fake->assertReportSent(fn (array $facts): bool => $facts['pkg.report_key'] === hash('sha256', (string) base64_decode($this->store->publicKey())));
    });
});

describe('a failed enrolment', function () {
    beforeEach(function () {
        $this->answer = fn () => Http::response('', 500);
        Http::fake([ENROLMENT_URL => fn () => ($this->answer)()]);
    });

    it('does not block the panel and is logged with the endpoint and the status', function (int $status, string $message) {
        $this->answer = fn () => Http::response(['error' => 'x'], $status);

        visitPanel();

        expect($this->store->isEnrolled())->toBeFalse()
            ->and($this->logged)->toBe([['level' => 'warning', 'message' => $message, 'context' => ['endpoint' => 'report_key.write', 'status' => $status]]]);
    })->with([
        'server error' => [500, 'Platform authorizer unavailable'],
        'rate limited' => [429, 'Platform authorizer unavailable'],
        'refused' => [403, 'Platform authorizer refused the report key'],
        'not allowed' => [401, 'Platform authorizer refused the report key'],
        'something else' => [200, 'Platform authorizer answered unexpectedly'],
    ]);

    it('is logged when the assertion has expired', function () {
        $this->answer = fn () => Http::response(['error' => 'expired'], 401);

        visitPanel();

        expect($this->logged)->toBe([['level' => 'warning', 'message' => 'Platform authorizer refused the report key', 'context' => ['endpoint' => 'report_key.write', 'status' => 401]]]);
    });

    it('is logged when the authorizer cannot be reached', function () {
        $this->answer = fn () => throw new ConnectionException('timed out');

        visitPanel();

        expect($this->logged)->toBe([['level' => 'warning', 'message' => 'Platform authorizer unreachable', 'context' => ['endpoint' => 'report_key.write']]]);
    });

    it('does not block the callback either', function () {
        returnFromAuthorizer()->assertRedirect('/platform')->assertSessionHas(PlatformAuthorization::SESSION_ASSERTION);

        expect($this->store->isEnrolled())->toBeFalse();
    });

    it('is tried again on a later request, not on every one', function () {
        visitPanel();
        visitPanel();

        Http::assertSentCount(1);

        Carbon::setTestNow(now()->addSeconds(301));
        $this->answer = fn () => Http::response('', 204);

        visitPanel();

        Http::assertSentCount(2);
        expect($this->store->isEnrolled())->toBeTrue();

        visitPanel();

        Http::assertSentCount(2);
    });

    it('is tried again at once when the vendor comes back from the authorizer', function () {
        visitPanel();
        $this->answer = fn () => Http::response('', 204);

        returnFromAuthorizer();

        Http::assertSentCount(2);
        expect($this->store->isEnrolled())->toBeTrue();
    });
});
