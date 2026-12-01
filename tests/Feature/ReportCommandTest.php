<?php

use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PlinCode\PlatformAuthorizer\Manifests\ManifestRepository;
use PlinCode\PlatformAuthorizer\Reports\ProvidesReportFacts;
use PlinCode\PlatformAuthorizer\Reports\ReportBuilder;
use PlinCode\PlatformAuthorizer\Reports\ReportKeyStore;
use PlinCode\PlatformAuthorizer\Testing\Signer;
use PlinCode\PlatformAuthorizer\Tests\Fixtures\ShopFacts;

beforeEach(function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_790_000_000));
    $this->signer = new Signer;
    config()->set('platform-authorizer', configFor($this->signer));
    // What the authorizer answers can be changed by a test: a second
    // Http::fake would never be reached, the first stub that matches wins.
    // The report key has been enrolled by a vendor visit, see ReportKeyTest.
    $this->store = app(ReportKeyStore::class);
    $this->store->markEnrolled();
    $this->answer = fn () => Http::response('', 204);
    Http::fake([REPORT_URL => fn () => ($this->answer)()]);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
    });
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A provider of application facts, registered in the container under a name
 * so the configuration can list it.
 *
 * @param  array<array-key, mixed>|Closure  $facts
 */
function provideFacts(string $name, array|Closure $facts): void
{
    app()->bind($name, fn () => new class($facts) implements ProvidesReportFacts
    {
        public function __construct(private readonly array|Closure $facts) {}

        public function facts(): array
        {
            return $this->facts instanceof Closure ? ($this->facts)() : $this->facts;
        }
    });
    config()->set('platform-authorizer.report.facts', [...config('platform-authorizer.report.facts', []), $name]);
}

/** The signed report the package sent last, as it went on the wire. */
function sentJws(): string
{
    return Http::recorded()->map(fn (array $pair): Request => $pair[0])->last()->body();
}

/** The payload of the report the package sent last, decoded. */
function sentReport(): array
{
    return json_decode(base64UrlDecode(explode('.', sentJws())[1]), true, flags: JSON_THROW_ON_ERROR);
}

function sentFacts(): array
{
    return sentReport()['facts'];
}

function loggedText(): string
{
    return json_encode(test()->logged);
}

/**
 * What was logged apart from the notes about facts of the package that
 * cannot be computed: the reference of this package, for one, is unknown
 * when Composer has no version control information for it.
 */
function delivered(): array
{
    return array_values(array_filter(test()->logged, fn (array $entry): bool => $entry['message'] !== 'Platform authorizer report fact unavailable'));
}

function loggedWith(string $message): array
{
    return collect(test()->logged)->where('message', $message)->pluck('context')->all();
}

function builtFacts(array $constructor = []): array
{
    return app()->make(ReportBuilder::class, $constructor)->build()->facts;
}

it('posts the signed envelope to the report url of the installation', function () {
    $this->artisan('platform-authorizer:report')->expectsOutputToContain('sent')->assertExitCode(0);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        [$header, $payload] = array_map('base64UrlDecode', array_slice(explode('.', $request->body()), 0, 2));
        $body = json_decode($payload, false, flags: JSON_THROW_ON_ERROR);

        return $request->method() === 'POST'
            && $request->url() === REPORT_URL
            && $request->hasHeader('Content-Type', 'application/jose')
            && ! $request->hasHeader('Authorization')
            && $header === '{"alg":"EdDSA","typ":"JWT"}'
            && array_keys(get_object_vars($body)) === ['v', 'product', 'sent_at', 'manifest_ver', 'facts', 'aud', 'ins']
            && $body->v === 1
            && $body->product === 'mizuno-run-club'
            && $body->sent_at === 1_790_000_000
            && $body->manifest_ver === null
            && $body->facts instanceof stdClass
            && $body->aud === 'https://auth.example.test'
            && $body->ins === 'mizuno-acme';
    });
});

it('signs the report with the key of the installation', function () {
    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    [$header, $payload, $signature] = explode('.', sentJws());

    expect(sodium_crypto_sign_verify_detached(base64UrlDecode($signature), $header.'.'.$payload, (string) base64_decode($this->store->publicKey())))->toBeTrue();
});

it('keeps the audience as the issuer of assertions is compared, without a trailing slash', function () {
    config()->set('platform-authorizer.url', 'https://auth.example.test/');

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentReport()['aud'])->toBe('https://auth.example.test');
});

it('reports the hash of the public key it signs with', function () {
    expect(builtFacts()['pkg.report_key'])->toBe(hash('sha256', (string) base64_decode($this->store->publicKey())));
});

it('does not send a report while the report key is not enrolled', function () {
    $this->store->markNotEnrolled();

    $this->artisan('platform-authorizer:report')
        ->expectsOutputToContain('enrolled the next time the vendor opens the platform panel')
        ->assertExitCode(1);

    Http::assertNothingSent();
    expect(delivered())->toBe([['level' => 'warning', 'message' => 'Platform authorizer report key not enrolled', 'context' => ['endpoint' => 'reports.write']]]);
});

it('forgets the enrolment when the authorizer holds no key or refuses the signature', function (int $status) {
    $this->answer = fn () => Http::response('', $status);

    $this->artisan('platform-authorizer:report')
        ->expectsOutputToContain('enrolled again the next time the vendor opens the platform panel')
        ->assertExitCode(1);

    expect($this->store->isEnrolled())->toBeFalse()
        ->and(delivered())->toBe([['level' => 'warning', 'message' => 'Platform authorizer did not accept the report key', 'context' => ['endpoint' => 'reports.write', 'status' => $status]]]);

    $this->artisan('platform-authorizer:report')->assertExitCode(1);

    Http::assertSentCount(1);
})->with([409, 401]);

it('keeps the enrolment when the authorizer is merely unavailable', function (int $status) {
    $this->answer = fn () => Http::response('', $status);

    $this->artisan('platform-authorizer:report')->assertExitCode(1);

    expect($this->store->isEnrolled())->toBeTrue();
})->with([400, 404, 429, 500]);

it('reports the installed version and reference of the package', function () {
    $facts = builtFacts();

    expect($facts['pkg.version'])->toBe(InstalledVersions::getPrettyVersion('plin-code/laravel-platform-authorizer') ?? 'unavailable')
        ->and($facts['pkg.reference'])->toBe(InstalledVersions::getReference('plin-code/laravel-platform-authorizer') ?? 'unavailable');
});

it('hashes the source of the package, so an edit shows up', function () {
    $directory = sys_get_temp_dir().'/authorizer-source-'.bin2hex(random_bytes(4));
    mkdir($directory.'/Nested', recursive: true);
    file_put_contents($directory.'/b.php', 'second');
    file_put_contents($directory.'/Nested/a.php', 'first');

    $hash = fn (): string => builtFacts(['sourcePath' => $directory])['pkg.source'];
    $original = $hash();

    expect($original)->toBe(hash('sha256', "Nested/a.php\0005\0first"."b.php\0006\0second"))
        ->and($hash())->toBe($original);

    file_put_contents($directory.'/b.php', 'edited');

    expect($hash())->not->toBe($original);

    array_map('unlink', [$directory.'/b.php', $directory.'/Nested/a.php']);
    rmdir($directory.'/Nested');
    rmdir($directory);
});

it('hashes the source of the package itself', function () {
    expect(builtFacts()['pkg.source'])->toMatch('/^[0-9a-f]{64}$/');
});

it('hashes the keys whatever the order they are written in', function () {
    $one = (new Signer('one', 'key-a'))->publicKey();
    $two = (new Signer('two', 'key-b'))->publicKey();

    config()->set('platform-authorizer.keys', ['key-a' => $one, 'key-b' => $two]);
    $hash = builtFacts()['pkg.keys'];

    config()->set('platform-authorizer.keys', ['key-b' => $two, 'key-a' => $one]);
    $reordered = builtFacts()['pkg.keys'];

    config()->set('platform-authorizer.keys', ['key-a' => $two, 'key-b' => $one]);

    expect($hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($reordered)->toBe($hash)
        ->and(builtFacts()['pkg.keys'])->not->toBe($hash);
});

it('hashes the settings that decide the checks', function (string $setting, mixed $value) {
    $hash = builtFacts()['pkg.config'];

    config()->set("platform-authorizer.{$setting}", $value);

    expect($hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and(builtFacts()['pkg.config'])->not->toBe($hash);
})->with([
    'url' => ['url', 'https://other.example.test'],
    'product' => ['product', 'another-product'],
    'guard' => ['guard', 'staff'],
    'expired status' => ['expired_status', 403],
    'grace' => ['livewire_grace_seconds', 3600],
    'protected namespaces' => ['protected_livewire_namespaces', ['App\\Livewire\\Platform']],
    'except routes' => ['except_routes', ['logout']],
    'global scope' => ['global_scope', 'everyone'],
    'route prefix' => ['route_prefix', 'somewhere-else'],
    'middleware' => ['middleware', ['web']],
]);

it('leaves the installation, the timeout and the order of lists out of the settings hash', function () {
    config()->set('platform-authorizer.except_routes', ['logout', 'login']);
    $hash = builtFacts()['pkg.config'];

    config()->set('platform-authorizer.installation', 'mizuno-another');
    config()->set('platform-authorizer.timeout', 9);
    config()->set('platform-authorizer.except_routes', ['login', 'logout']);

    expect(builtFacts()['pkg.config'])->toBe($hash);
});

it('names the default pennant store and its driver', function () {
    expect(builtFacts()['pkg.pennant_store'])->toBe('platform-authorizer:platform-authorizer');

    config()->set('pennant.default', 'array');
    config()->set('pennant.stores', ['array' => ['driver' => 'array']]);

    expect(builtFacts()['pkg.pennant_store'])->toBe('array:array');

    config()->set('pennant.default', null);
    config()->set('pennant.stores', []);

    expect(builtFacts()['pkg.pennant_store'])->toBe('database:unknown');
});

it('says the manifest is missing and has no version when none is stored', function () {
    $facts = builtFacts();

    expect($facts['pkg.manifest'])->toBe('missing')
        ->and($facts['pkg.manifest_state'])->toBe('missing');

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentReport()['manifest_ver'])->toBeNull();
});

it('hashes a valid stored manifest and reports its version', function () {
    $token = $this->signer->sign(manifestClaims(['ver' => 7]));
    app(ManifestRepository::class)->store($token);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts()['pkg.manifest'])->toBe(hash('sha256', $token))
        ->and(sentFacts()['pkg.manifest_state'])->toBe('valid')
        ->and(sentReport()['manifest_ver'])->toBe(7);
});

it('reports the reason a stored manifest is refused and sends no version', function () {
    $token = (new Signer('another-seed'))->sign(manifestClaims(['ver' => 7]));
    DB::table('feature_manifests')->insert(['installation' => 'mizuno-acme', 'token' => $token, 'created_at' => now(), 'updated_at' => now()]);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts()['pkg.manifest'])->toBe(hash('sha256', $token))
        ->and(sentFacts()['pkg.manifest_state'])->toBe('bad_signature')
        ->and(sentReport()['manifest_ver'])->toBeNull();
});

it('reports the environment and the debug flag', function (bool $debug) {
    config()->set('app.debug', $debug);

    expect(builtFacts()['app.env'])->toBe('testing')
        ->and(builtFacts()['app.debug'])->toBe($debug ? 'true' : 'false');
})->with([true, false]);

it('reports unavailable for a fact that cannot be computed and sends the rest', function () {
    config()->set('platform-authorizer.middleware', ["\xB1\x31"]);
    Schema::drop('feature_manifests');

    $facts = builtFacts(['package' => 'nobody/nothing', 'sourcePath' => '/nonexistent/source']);

    expect($facts)->toMatchArray([
        'pkg.version' => 'unavailable',
        'pkg.reference' => 'unavailable',
        'pkg.source' => 'unavailable',
        'pkg.config' => 'unavailable',
        'pkg.manifest' => 'unavailable',
        'pkg.manifest_state' => 'unreadable',
    ])
        ->and($facts['pkg.keys'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($facts['app.env'])->toBe('testing');

    $unavailable = collect(loggedWith('Platform authorizer report fact unavailable'))->pluck('fact')->all();

    expect($unavailable)->toContain('pkg.version', 'pkg.reference', 'pkg.source', 'pkg.config', 'pkg.manifest');
});

it('still sends the report when facts of the package are unavailable', function () {
    Schema::drop('feature_manifests');

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->toHaveKeys(['pkg.version', 'pkg.source', 'pkg.keys', 'pkg.config']);
});

it('adds the facts of the application, resolved from the container', function () {
    config()->set('platform-authorizer.report.facts', [ShopFacts::class]);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->toMatchArray(['shop.build' => 'a1b2c3d', 'shop.modules' => '12'])
        ->and(array_slice(array_keys(sentFacts()), 0, 2))->toBe(['pkg.version', 'pkg.reference'])
        ->and(delivered())->toBe([]);
});

it('refuses a fact of the application under the package prefix', function () {
    provideFacts('provider.one', ['pkg.version' => 'forged', 'pkg.extra' => 'x', 'shop.build' => 'ok']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts()['pkg.version'])->not->toBe('forged')
        ->and(sentFacts())->not->toHaveKey('pkg.extra')
        ->and(sentFacts()['shop.build'])->toBe('ok')
        ->and(loggedWith('Platform authorizer report fact dropped'))->toBe([
            ['key' => 'pkg.version', 'reason' => 'reserved'],
            ['key' => 'pkg.extra', 'reason' => 'reserved'],
        ]);
});

it('drops a fact that breaks the protocol, warns with the key only and sends the rest', function (string $key, mixed $value, string $reason) {
    provideFacts('provider.one', [$key => $value, 'shop.build' => 'ok']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->not->toHaveKey($key)
        ->and(sentFacts()['shop.build'])->toBe('ok')
        ->and(loggedWith('Platform authorizer report fact dropped'))->toBe([['key' => $key, 'reason' => $reason]])
        ->and(loggedText())->not->toContain('SECRET-VALUE');
})->with([
    'upper case key' => ['Shop.Build', 'SECRET-VALUE', 'key'],
    'key with a space' => ['shop build', 'SECRET-VALUE', 'key'],
    'key starting with a dot' => ['.shop', 'SECRET-VALUE', 'key'],
    'key of 65 characters' => [str_repeat('a', 65), 'SECRET-VALUE', 'key'],
    'empty key' => ['', 'SECRET-VALUE', 'key'],
    'key ending with a newline' => ["shop\n", 'SECRET-VALUE', 'key'],
    'value of 257 bytes' => ['shop.big', 'SECRET-VALUE'.str_repeat('x', 245), 'value'],
    'value that is not text' => ['shop.number', 12345, 'value'],
    'value that is not utf-8' => ['shop.binary', "SECRET-VALUE\xB1", 'value'],
]);

it('keeps the fact of the package when the application offers the same key', function () {
    provideFacts('provider.one', ['app.env' => 'SECRET-VALUE']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts()['app.env'])->toBe('testing')
        ->and(loggedWith('Platform authorizer report fact dropped'))->toBe([['key' => 'app.env', 'reason' => 'duplicate']])
        ->and(loggedText())->not->toContain('SECRET-VALUE');
});

it('accepts the longest key and the longest value', function () {
    $key = 'a'.str_repeat('b', 63);
    provideFacts('provider.one', [$key => str_repeat('v', 256), 'shop.empty' => '']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->toHaveKey($key, str_repeat('v', 256))
        ->and(sentFacts())->toHaveKey('shop.empty', '')
        ->and(delivered())->toBe([]);
});

it('keeps a fact that two providers offer once, from the first', function () {
    provideFacts('provider.one', ['shop.build' => 'first']);
    provideFacts('provider.two', ['shop.build' => 'second', 'shop.other' => 'ok']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->toMatchArray(['shop.build' => 'first', 'shop.other' => 'ok'])
        ->and(loggedWith('Platform authorizer report fact dropped'))->toBe([['key' => 'shop.build', 'reason' => 'duplicate']]);
});

it('drops the overflow past 64 facts and keeps the facts of the package', function () {
    $own = count(builtFacts());
    provideFacts('provider.one', collect(range(1, 80))->mapWithKeys(fn (int $number): array => ["shop.fact-{$number}" => 'SECRET-VALUE'])->all());

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    $dropped = loggedWith('Platform authorizer report fact dropped');

    expect(sentFacts())->toHaveCount(64)
        ->and(sentFacts())->toHaveKeys(['pkg.version', 'pkg.source', 'pkg.manifest', 'app.env'])
        ->and($dropped)->toHaveCount(80 - (64 - $own))
        ->and($dropped[0])->toBe(['key' => 'shop.fact-'.(64 - $own + 1), 'reason' => 'overflow'])
        ->and(loggedText())->not->toContain('SECRET-VALUE');
});

it('never signs a payload above 8 KB, nor sends a body above 12 KB', function () {
    provideFacts('provider.one', collect(range(1, 60))->mapWithKeys(fn (int $number): array => ["shop.fact-{$number}" => str_repeat('é', 128)])->all());

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    $payload = base64UrlDecode(explode('.', sentJws())[1]);
    $dropped = loggedWith('Platform authorizer report fact dropped');

    expect(strlen($payload))->toBeLessThanOrEqual(8192)
        ->and(strlen($payload))->toBeGreaterThan(7500)
        ->and(strlen(sentJws()))->toBeLessThanOrEqual(12288)
        ->and($dropped)->not->toBeEmpty()
        ->and(collect($dropped)->pluck('reason')->unique()->all())->toBe(['size'])
        ->and(sentFacts())->toHaveKey('app.debug')
        ->and(sentFacts()['shop.fact-1'])->toBe(str_repeat('é', 128));
});

it('skips a provider that cannot be used and asks the others', function () {
    provideFacts('provider.throws', fn () => throw new RuntimeException('SECRET-VALUE'));
    provideFacts('provider.fine', ['shop.build' => 'ok']);
    config()->set('platform-authorizer.report.facts', ['No\\Such\\Provider', stdClass::class, 'provider.throws', 42, 'provider.fine']);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts()['shop.build'])->toBe('ok')
        ->and(loggedWith('Platform authorizer report facts provider skipped'))->toBe([
            ['provider' => 'No\\Such\\Provider', 'reason' => 'unresolvable'],
            ['provider' => stdClass::class, 'reason' => 'not_a_provider'],
            ['provider' => 'provider.throws', 'reason' => 'failed', 'exception' => RuntimeException::class],
            ['reason' => 'invalid'],
        ])
        ->and(loggedText())->not->toContain('SECRET-VALUE');
});

it('ignores a providers setting that is not a list', function () {
    config()->set('platform-authorizer.report.facts', 'App\\ShopFacts');

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect(sentFacts())->toHaveKey('pkg.version')
        ->and(loggedWith('Platform authorizer report facts provider skipped'))->toBe([['reason' => 'invalid']]);
});

it('fails with a warning and no exception when the authorizer refuses the report', function (int $status, string $message) {
    $this->answer = fn () => Http::response('SECRET-BODY', $status);

    $this->artisan('platform-authorizer:report')->expectsOutputToContain('not delivered')->assertExitCode(1);

    expect(delivered())->toHaveCount(1)
        ->and(delivered()[0]['level'])->toBe('warning')
        ->and(delivered()[0]['message'])->toBe($message)
        ->and(delivered()[0]['context'])->toBe(['endpoint' => 'reports.write', 'status' => $status])
        ->and(loggedText())->not->toContain('SECRET-BODY');
})->with([
    'malformed' => [400, 'Platform authorizer unavailable'],
    'unknown installation' => [404, 'Platform authorizer does not know this installation'],
    'rate limited' => [429, 'Platform authorizer unavailable'],
    'server error' => [500, 'Platform authorizer unavailable'],
    'redirect' => [302, 'Platform authorizer unavailable'],
    'accepted with a body' => [200, 'Platform authorizer answered unexpectedly'],
    'forbidden' => [403, 'Platform authorizer answered unexpectedly'],
]);

it('fails with a warning when the authorizer is unreachable', function () {
    $this->answer = fn () => throw new ConnectionException('cURL error 28: timed out');

    $this->artisan('platform-authorizer:report')->expectsOutputToContain('not delivered')->assertExitCode(1);

    expect(delivered())->toHaveCount(1)
        ->and(delivered()[0]['level'])->toBe('warning')
        ->and(delivered()[0]['message'])->toBe('Platform authorizer unreachable')
        ->and(delivered()[0]['context'])->toBe(['endpoint' => 'reports.write']);
});

it('does not retry a refused report', function () {
    $this->answer = fn () => Http::response('', 500);

    $this->artisan('platform-authorizer:report')->assertExitCode(1);

    Http::assertSentCount(1);
});

it('fails, naming the setting, when the configuration cannot be used', function () {
    config()->set('platform-authorizer.keys', []);

    $this->artisan('platform-authorizer:report')->expectsOutputToContain('[keys]')->assertExitCode(1);

    Http::assertNothingSent();
    expect(delivered())->toBe([['level' => 'error', 'message' => 'Platform authorizer configuration is invalid', 'context' => ['setting' => 'keys']]]);
});

it('prints the facts and sends nothing on a dry run', function () {
    config()->set('platform-authorizer.report.facts', [ShopFacts::class]);

    $exitCode = Artisan::call('platform-authorizer:report', ['--dry-run' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('pkg.version', 'shop.build', 'a1b2c3d', 'Dry run, nothing was sent');

    Http::assertNothingSent();
});

it('is registered and scheduled every hour, half an hour after the synchronisation', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'platform-authorizer:report'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('30 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
