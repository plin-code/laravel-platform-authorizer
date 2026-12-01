<?php

namespace PlinCode\PlatformAuthorizer\Reports;

use Closure;
use Composer\InstalledVersions;
use FilesystemIterator;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\FeatureManager;
use OutOfBoundsException;
use PlinCode\PlatformAuthorizer\Exceptions\InvalidConfigurationException;
use PlinCode\PlatformAuthorizer\Manifests\ManifestRepository;
use PlinCode\PlatformAuthorizer\Manifests\ManifestVerifier;
use PlinCode\PlatformAuthorizer\Settings;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/**
 * Collects the facts of the integrity report and encodes them within the
 * limits of the wire format. The report raises the bar for tampering, it
 * does not prove anything: whoever owns the code can build a report by hand.
 *
 * Every fact of the package is computed on its own, so one that cannot be
 * computed reads `unavailable` and the rest are still reported. A fact that
 * breaks the limits is dropped, never the report. Logs name the fact and a
 * reason code, never a value.
 */
final class ReportBuilder
{
    public const int MAX_PAYLOAD_BYTES = 8192;

    private const int FORMAT_VERSION = 1;

    private const int MAX_FACTS = 64;

    private const int MAX_VALUE_BYTES = 256;

    private const string KEY_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    private const string RESERVED_PREFIX = 'pkg.';

    private const string UNAVAILABLE = 'unavailable';

    private const string PACKAGE = 'plin-code/laravel-platform-authorizer';

    /**
     * @param  string  $package  the Composer name of this package
     * @param  string|null  $sourcePath  the directory hashed for `pkg.source`, the source of this package when null
     */
    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly string $package = self::PACKAGE,
        private readonly ?string $sourcePath = null,
    ) {}

    /**
     * @throws InvalidConfigurationException
     */
    public function build(): Report
    {
        $settings = $this->app->make(Settings::class);
        [$manifestHash, $manifestState, $manifestVersion] = $this->inspectManifest();

        $facts = [
            'pkg.version' => $this->fact('pkg.version', fn (): string => $this->installed(InstalledVersions::getPrettyVersion(...))),
            'pkg.reference' => $this->fact('pkg.reference', fn (): string => $this->installed(InstalledVersions::getReference(...))),
            'pkg.source' => $this->fact('pkg.source', fn (): string => $this->sourceHash()),
            'pkg.keys' => $this->fact('pkg.keys', fn (): string => $this->keysHash($settings)),
            'pkg.report_key' => $this->fact('pkg.report_key', fn (): string => $this->reportKeyHash()),
            'pkg.config' => $this->fact('pkg.config', fn (): string => $this->configHash($settings)),
            'pkg.pennant_store' => $this->fact('pkg.pennant_store', fn (): string => $this->pennantStore()),
            'pkg.manifest' => $manifestHash,
            'pkg.manifest_state' => $manifestState,
            'app.env' => $this->fact('app.env', fn (): string => (string) $this->app->environment()),
            'app.debug' => $this->fact('app.debug', fn (): string => $this->config->get('app.debug') ? 'true' : 'false'),
        ];

        $sentAt = now()->getTimestamp();

        foreach ($this->applicationFacts() as [$key, $value]) {
            $reason = $this->refusal($facts, $key, $value);

            if ($reason === null && count($facts) >= self::MAX_FACTS) {
                $reason = 'overflow';
            }

            if ($reason === null && strlen($this->encode($settings, $sentAt, $manifestVersion, [...$facts, (string) $key => $value])) > self::MAX_PAYLOAD_BYTES) {
                $reason = 'size';
            }

            if ($reason !== null) {
                Log::warning('Platform authorizer report fact dropped', ['key' => $this->printable($key), 'reason' => $reason]);

                continue;
            }

            $facts[(string) $key] = $value;
        }

        return new Report($this->encode($settings, $sentAt, $manifestVersion, $facts), $facts, $manifestVersion);
    }

    /**
     * The reason a fact of the application cannot go into the report, or
     * null when it can. The package facts are already in, so they win.
     *
     * @param  array<string, string>  $facts
     * @return 'reserved'|'key'|'duplicate'|'value'|null
     */
    private function refusal(array $facts, mixed $key, mixed $value): ?string
    {
        $key = (string) $key;

        return match (true) {
            str_starts_with($key, self::RESERVED_PREFIX) => 'reserved',
            preg_match(self::KEY_PATTERN, $key) !== 1 => 'key',
            array_key_exists($key, $facts) => 'duplicate',
            ! is_string($value) || ! self::fits($value) => 'value',
            default => null,
        };
    }

    /**
     * The facts the application provides, in the order of the configured
     * providers. A provider that cannot be used is skipped and the others
     * are still asked.
     *
     * @return list<array{0: mixed, 1: mixed}> key and value pairs, unchecked
     */
    private function applicationFacts(): array
    {
        $providers = $this->config->get('platform-authorizer.report.facts', []);

        if (! is_array($providers)) {
            Log::warning('Platform authorizer report facts provider skipped', ['reason' => 'invalid']);

            return [];
        }

        $pairs = [];

        foreach ($providers as $class) {
            if (! is_string($class) || $class === '') {
                Log::warning('Platform authorizer report facts provider skipped', ['reason' => 'invalid']);

                continue;
            }

            try {
                $provider = $this->app->make($class);
            } catch (Throwable) {
                Log::warning('Platform authorizer report facts provider skipped', ['provider' => $class, 'reason' => 'unresolvable']);

                continue;
            }

            if (! $provider instanceof ProvidesReportFacts) {
                Log::warning('Platform authorizer report facts provider skipped', ['provider' => $class, 'reason' => 'not_a_provider']);

                continue;
            }

            try {
                $facts = $provider->facts();
            } catch (Throwable $exception) {
                Log::warning('Platform authorizer report facts provider skipped', ['provider' => $class, 'reason' => 'failed', 'exception' => $exception::class]);

                continue;
            }

            foreach ($facts as $key => $value) {
                $pairs[] = [$key, $value];
            }
        }

        return $pairs;
    }

    /**
     * Runs one computation of the package. Whatever goes wrong, including a
     * value the wire format would refuse, comes out as `unavailable`.
     *
     * @param  Closure(): string  $compute
     */
    private function fact(string $key, Closure $compute): string
    {
        try {
            $value = $compute();

            if (self::fits($value)) {
                return $value;
            }

            Log::warning('Platform authorizer report fact unavailable', ['fact' => $key, 'reason' => 'value']);
        } catch (Throwable $exception) {
            Log::warning('Platform authorizer report fact unavailable', ['fact' => $key, 'exception' => $exception::class]);
        }

        return self::UNAVAILABLE;
    }

    /**
     * @param  Closure(string): (string|null)  $read
     */
    private function installed(Closure $read): string
    {
        return $read($this->package) ?? throw new OutOfBoundsException('The package is not known to Composer.');
    }

    /**
     * Hashes every file of the package source with its relative path, so an
     * edit made inside `vendor` changes the fact. The length of each file is
     * part of the input, so moving bytes from one file to the next does not
     * go unnoticed.
     */
    private function sourceHash(): string
    {
        $root = rtrim($this->sourcePath ?? dirname(__DIR__), '/\\');
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $file->getPathname();
            }
        }

        if ($files === []) {
            throw new RuntimeException('The source of the package is empty.');
        }

        ksort($files, SORT_STRING);

        $hash = hash_init('sha256');

        foreach ($files as $relative => $path) {
            $contents = file_get_contents($path);

            if ($contents === false) {
                throw new RuntimeException('A source file cannot be read.');
            }

            hash_update($hash, $relative."\0".strlen($contents)."\0".$contents);
        }

        return hash_final($hash);
    }

    /**
     * The hash of the raw public key of the installation, which the vendor
     * can compare with the key it enrolled.
     */
    private function reportKeyHash(): string
    {
        $publicKey = base64_decode($this->app->make(ReportKeyStore::class)->publicKey(), true);

        return $publicKey === false ? throw new RuntimeException('The report key is not valid base64.') : hash('sha256', $publicKey);
    }

    private function keysHash(Settings $settings): string
    {
        $keys = $settings->keys;
        ksort($keys, SORT_STRING);

        $input = '';

        foreach ($keys as $kid => $publicKey) {
            $input .= $kid."\0".$publicKey."\n";
        }

        return hash('sha256', $input);
    }

    /**
     * Hashes the settings that decide who gets in and which flags apply.
     * The installation slug is left out because it differs on every
     * installation, the timeout because it changes no decision, and the keys
     * because they have a fact of their own. Lists whose order means nothing
     * are sorted, so reordering them is not reported as a change.
     */
    private function configHash(Settings $settings): string
    {
        $namespaces = $settings->protectedLivewireNamespaces;
        $routes = $settings->exceptRoutes;
        sort($namespaces, SORT_STRING);
        sort($routes, SORT_STRING);

        return hash('sha256', json_encode([
            'url' => $settings->url,
            'product' => $settings->product,
            'guard' => $settings->guard,
            'expired_status' => $settings->expiredStatus,
            'livewire_grace_seconds' => $settings->livewireGraceSeconds,
            'protected_livewire_namespaces' => $namespaces,
            'except_routes' => $routes,
            'global_scope' => $settings->globalScope,
            'route_prefix' => $this->config->get('platform-authorizer.route_prefix'),
            'middleware' => $this->config->get('platform-authorizer.middleware'),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The default Pennant store and the driver behind it, since pointing the
     * default at another store is a way to bypass the signed flags.
     */
    private function pennantStore(): string
    {
        if (! class_exists(FeatureManager::class)) {
            return 'none';
        }

        $name = $this->config->get('pennant.default') ?? 'database';

        if (! is_string($name)) {
            throw new RuntimeException('The default Pennant store is not a name.');
        }

        $driver = $this->config->get("pennant.stores.{$name}.driver");

        return $name.':'.(is_string($driver) ? $driver : 'unknown');
    }

    /**
     * The hash of the stored manifest token, how it fares when verified and
     * its version when it verifies. The token is read once, so the report
     * holds one verification and one AssertionRejected event at most.
     *
     * @return array{0: string, 1: string, 2: int|null}
     */
    private function inspectManifest(): array
    {
        try {
            $token = $this->app->make(ManifestRepository::class)->storedToken();
        } catch (Throwable $exception) {
            Log::warning('Platform authorizer report fact unavailable', ['fact' => 'pkg.manifest', 'exception' => $exception::class]);

            return [self::UNAVAILABLE, $exception instanceof QueryException ? 'unreadable' : self::UNAVAILABLE, null];
        }

        if ($token === null) {
            return ['missing', 'missing', null];
        }

        try {
            $verification = $this->app->make(ManifestVerifier::class)->check($token);
        } catch (Throwable $exception) {
            Log::warning('Platform authorizer report fact unavailable', ['fact' => 'pkg.manifest_state', 'exception' => $exception::class]);

            return [hash('sha256', $token), self::UNAVAILABLE, null];
        }

        return [hash('sha256', $token), $verification->reason ?? 'valid', $verification->manifest?->version];
    }

    /**
     * @param  array<string, string>  $facts
     */
    private function encode(Settings $settings, int $sentAt, ?int $manifestVersion, array $facts): string
    {
        // The audience and the installation are part of what is signed, so a
        // report cannot be replayed on another authorizer or for another
        // installation. They count against the size limit with the rest.
        // The facts are an object even when their keys are numbers or when
        // there are none, and the contents stay readable instead of being
        // inflated by escapes, which counts against the size limit.
        return json_encode([
            'v' => self::FORMAT_VERSION,
            'product' => $settings->product,
            'sent_at' => $sentAt,
            'manifest_ver' => $manifestVersion,
            'facts' => (object) $facts,
            'aud' => $settings->url,
            'ins' => $settings->installation,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function fits(string $value): bool
    {
        return strlen($value) <= self::MAX_VALUE_BYTES && mb_check_encoding($value, 'UTF-8');
    }

    /**
     * A key as it may appear in a log: cut short and valid UTF-8, because
     * the application chose it and nothing here has checked it yet.
     */
    private function printable(mixed $key): string
    {
        return mb_scrub(substr((string) $key, 0, self::MAX_VALUE_BYTES));
    }
}
