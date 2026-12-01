<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use PlinCode\PlatformAuthorizer\PlatformAuthorizerServiceProvider;

it('registers the service provider', function () {
    expect(app()->getProvider(PlatformAuthorizerServiceProvider::class))->not->toBeNull();
});

it('publishes the configuration and the migration under the tags the readme names', function (string $tag) {
    expect(ServiceProvider::pathsToPublish(PlatformAuthorizerServiceProvider::class, $tag))->not->toBeEmpty();
})->with(['platform-authorizer-config', 'platform-authorizer-migrations']);

it('registers the routes of the round trip and the commands', function () {
    expect(Route::has('platform-authorizer.redirect'))->toBeTrue()
        ->and(Route::has('platform-authorizer.callback'))->toBeTrue()
        ->and(Artisan::all())->toHaveKeys(['platform-authorizer:sync-flags', 'platform-authorizer:report']);
});

it('ships a configuration that answers an expired authorization with 419', function () {
    expect((require __DIR__.'/../config/platform-authorizer.php')['expired_status'])->toBe(419);
});

it('ships a configuration that reads nothing from the environment but the installation slug', function () {
    $source = (string) file_get_contents(__DIR__.'/../config/platform-authorizer.php');

    expect(preg_match_all('/env\(/', $source))->toBe(1)
        ->and($source)->toContain("env('PLATFORM_INSTALLATION')");
});

it('ships a configuration with no application facts for the integrity report', function () {
    expect((require __DIR__.'/../config/platform-authorizer.php')['report'])->toBe(['facts' => []]);
});

it('publishes the migration of the report key next to the one of the manifests', function () {
    $published = array_keys(ServiceProvider::pathsToPublish(PlatformAuthorizerServiceProvider::class, 'platform-authorizer-migrations'));

    expect(implode(' ', $published))->toContain('create_feature_manifests_table', 'create_report_keys_table');
});
