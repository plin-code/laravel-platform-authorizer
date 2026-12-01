<?php

namespace PlinCode\PlatformAuthorizer;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Pennant\FeatureManager;
use Livewire\Component;
use Livewire\Livewire;
use PlinCode\PlatformAuthorizer\Commands\ReportCommand;
use PlinCode\PlatformAuthorizer\Commands\SyncFlagsCommand;
use PlinCode\PlatformAuthorizer\Http\Middleware\RequirePlatformAuthorization;
use PlinCode\PlatformAuthorizer\Http\ProtectedComponentGuard;
use PlinCode\PlatformAuthorizer\Manifests\ManifestCache;
use PlinCode\PlatformAuthorizer\Pennant\SignedFeatureDriver;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

use function Livewire\on;

class PlatformAuthorizerServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-platform-authorizer')
            ->hasConfigFile('platform-authorizer')
            ->hasViews()
            ->hasTranslations()
            ->hasRoute('web')
            ->hasCommands([SyncFlagsCommand::class, ReportCommand::class])
            ->hasMigrations(['create_feature_manifests_table', 'create_report_keys_table']);
    }

    public function packageBooted(): void
    {
        // A flag changed on the authorizer reaches the installation within
        // the hour, and a rolled back manifest is caught by the same run.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SyncFlagsCommand::class)->hourly()->withoutOverlapping();

            // Half an hour apart from the synchronisation, so the two calls
            // never reach the authorizer in the same minute.
            $schedule->command(ReportCommand::class)->hourlyAt(30)->withoutOverlapping();
        });

        // The driver exists only where Pennant is installed. Registering it
        // here, before the application defines its features, makes it
        // available under the name the Pennant configuration uses.
        if (class_exists(FeatureManager::class)) {
            $this->callAfterResolving(FeatureManager::class, function (FeatureManager $manager): void {
                $manager->extend('platform-authorizer', fn (Application $app): SignedFeatureDriver => new SignedFeatureDriver($app));
            });
        }

        // Livewire replays this middleware on update requests of the routes
        // that use it, so a page already open is checked again on every call.
        if (class_exists(Livewire::class)) {
            Livewire::addPersistentMiddleware([RequirePlatformAuthorization::class]);
            on('hydrate', fn (Component $component) => ProtectedComponentGuard::check($component));
        }
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(ManifestCache::class);

        // Resolved on demand: an application that has not been configured yet
        // must still be able to run artisan commands.
        $this->app->singleton(PlatformAuthorization::class);

        $this->app->bind(Settings::class, fn (): Settings => Settings::fromConfig((array) config('platform-authorizer')));
    }
}
