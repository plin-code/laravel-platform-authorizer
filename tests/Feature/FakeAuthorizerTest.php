<?php

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use PHPUnit\Framework\AssertionFailedError;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationExpiredException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationRejectedException;
use PlinCode\PlatformAuthorizer\Manifests\ManifestRepository;
use PlinCode\PlatformAuthorizer\PlatformAuthorization;
use PlinCode\PlatformAuthorizer\Testing\FakeAuthorizer;
use PlinCode\PlatformAuthorizer\Testing\Signer;
use PlinCode\PlatformAuthorizer\Tests\Fixtures\ShopFacts;

beforeEach(function () {
    // An application configures the real key and its own values; the fake
    // adds the key of the test signer next to them.
    config()->set('platform-authorizer', configFor(new Signer('the-real-seed', 'real-key'), ['keys' => [
        'real-key' => (new Signer('the-real-seed', 'real-key'))->publicKey(),
    ]]));
    Feature::define('check-in', fn () => false);
    $this->fake = FakeAuthorizer::install();
    $this->user = new GenericUser(['id' => 1, 'email' => 'staff@example.test']);
});

it('adds the test key to the configured ones and keeps the others', function () {
    expect(array_keys(config('platform-authorizer.keys')))->toBe(['real-key', $this->fake->signer()->keyId()]);
});

it('refuses to install itself outside the tests', function () {
    $this->app->instance('env', 'production');

    try {
        expect(fn () => FakeAuthorizer::install())->toThrow(LogicException::class);
    } finally {
        // The rollback that ends the test would ask for confirmation.
        $this->app->instance('env', 'testing');
    }
});

it('grants an authorization valid for the user', function () {
    $this->fake->grant($this->user);

    $this->actingAs($this->user);

    expect(app(PlatformAuthorization::class)->isGranted())->toBeTrue();

    $this->actingAs(new GenericUser(['id' => 2, 'email' => 'someone@example.test']));

    expect(app(PlatformAuthorization::class)->isGranted())->toBeFalse();
});

it('sets flags without an authorization, so a test can start from a known state', function () {
    $this->fake->setFlags(['check-in' => true]);

    expect(Feature::for('__global__')->active('check-in'))->toBeTrue()
        ->and($this->fake->flags())->toBe(['check-in' => true])
        ->and($this->fake->version())->toBe(1)
        ->and(app(ManifestRepository::class)->current()?->version)->toBe(1);

    $this->fake->setFlags(['check-in' => false]);

    expect(Feature::for('__global__')->active('check-in'))->toBeFalse()
        ->and($this->fake->version())->toBe(2);
});

it('signs an empty flag set as an object when a write empties it', function () {
    $this->fake->setFlags(['check-in' => true]);
    $this->fake->grant();

    Feature::purge();

    expect($this->fake->flags())->toBe([])
        ->and($this->fake->version())->toBe(2)
        ->and($this->fake->writes())->toBe(1)
        ->and(app(ManifestRepository::class)->current()?->version)->toBe(2)
        ->and(Feature::for('__global__')->active('check-in'))->toBeFalse();
});

it('round trips flags named with digits through a write', function () {
    $this->fake->grant();

    Feature::for('__global__')->activate('0');

    expect($this->fake->flags())->toBe(['0' => true])
        ->and(Feature::for('__global__')->active('0'))->toBeTrue();

    Feature::for('__global__')->activate('1');
    Feature::for('__global__')->deactivate('2');

    expect($this->fake->flags())->toBe(['0' => true, '1' => true, '2' => false])
        ->and(app(ManifestRepository::class)->current()?->flags)->toBe(['0' => true, '1' => true, '2' => false])
        ->and(Feature::for('__global__')->active('2'))->toBeFalse();
});

it('sets flags named with digits', function () {
    $this->fake->setFlags(['0' => true, '1' => false]);

    expect($this->fake->flags())->toBe(['0' => true, '1' => false])
        ->and(Feature::for('__global__')->active('0'))->toBeTrue()
        ->and(Feature::for('__global__')->active('1'))->toBeFalse();
});

it('fails loudly when the manifest it builds is refused, and keeps its state', function () {
    app(ManifestRepository::class)->store($this->fake->signer()->sign(manifestClaims(['ver' => 50])));

    expect(fn () => $this->fake->setFlags(['check-in' => true]))->toThrow(LogicException::class, 'refused')
        ->and($this->fake->version())->toBe(0)
        ->and($this->fake->flags())->toBe([]);
});

it('answers flag writes like the authorizer, one version per change', function () {
    $this->fake->grant();

    Feature::activateForEveryone('check-in');
    Feature::for('__global__')->activate('check-in');

    expect(Feature::for('__global__')->active('check-in'))->toBeTrue()
        ->and($this->fake->flags())->toBe(['check-in' => true])
        ->and($this->fake->version())->toBe(1)
        ->and($this->fake->writes())->toBe(1);
});

it('refuses writes like the authorizer does', function (array $claims, ?Signer $signer, string $exception) {
    $this->fake->grant(claims: $claims, signer: $signer);

    expect(fn () => Feature::for('__global__')->activate('check-in'))->toThrow($exception);
    expect($this->fake->writes())->toBe(0);
})->with([
    'an expired assertion' => [['exp' => now()->getTimestamp() - 3600], null, AuthorizationExpiredException::class],
    'an assertion of another key' => [[], new Signer('another-seed', 'other-key'), AuthorizationRejectedException::class],
]);

it('serves the latest manifest to the synchronisation', function () {
    $this->fake->setFlags(['check-in' => true]);
    DB::table('feature_manifests')->delete();

    $this->artisan('platform-authorizer:sync-flags')->assertExitCode(0);

    expect(app(ManifestRepository::class)->current()?->flags)->toBe(['check-in' => true]);
});

it('reports that no manifest exists before the first one is issued', function () {
    $this->artisan('platform-authorizer:sync-flags')->expectsOutputToContain('No manifest')->assertExitCode(0);
});

it('records the integrity reports it receives and answers them with 204', function () {
    expect($this->fake->reports())->toBe([])
        ->and($this->fake->reportFacts())->toBe([]);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);
    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    expect($this->fake->reports())->toHaveCount(2)
        ->and($this->fake->reports()[0])->toHaveKeys(['v', 'product', 'sent_at', 'manifest_ver', 'facts'])
        ->and($this->fake->reportFacts())->toHaveKeys(['pkg.version', 'pkg.source', 'app.env']);
});

it('asserts that a report was sent, optionally with a condition on its facts', function () {
    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    $this->fake->assertReportSent();
    $this->fake->assertReportSent(fn (array $facts): bool => $facts['app.env'] === 'testing');
    $this->fake->assertReportSent(fn (array $facts, array $report): bool => $report['product'] === 'mizuno-run-club' && $report['manifest_ver'] === null);

    expect(fn () => $this->fake->assertReportSent(fn (array $facts): bool => $facts['app.env'] === 'production'))
        ->toThrow(AssertionFailedError::class, 'satisfied the callback')
        ->and(fn () => $this->fake->assertNoReportSent())->toThrow(AssertionFailedError::class);
});

it('asserts that no report was sent', function () {
    $this->fake->assertNoReportSent();

    expect(fn () => $this->fake->assertReportSent())->toThrow(AssertionFailedError::class, 'No integrity report was sent');
});

it('sees the facts the application adds and the manifest version of the fake', function () {
    config()->set('platform-authorizer.report.facts', [ShopFacts::class]);
    $this->fake->setFlags(['check-in' => true]);

    $this->artisan('platform-authorizer:report')->assertExitCode(0);

    $this->fake->assertReportSent(fn (array $facts, array $report): bool => $facts['shop.build'] === 'a1b2c3d'
        && $facts['pkg.manifest_state'] === 'valid'
        && $report['manifest_ver'] === 1);
});
