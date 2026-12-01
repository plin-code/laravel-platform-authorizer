<?php

namespace PlinCode\PlatformAuthorizer\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PlinCode\PlatformAuthorizer\Client\AuthorizerClient;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizerUnavailableException;
use PlinCode\PlatformAuthorizer\Exceptions\InvalidConfigurationException;
use PlinCode\PlatformAuthorizer\Exceptions\ReportKeyRefusedException;
use PlinCode\PlatformAuthorizer\Reports\ReportBuilder;
use PlinCode\PlatformAuthorizer\Reports\ReportKeyStore;
use Throwable;

/**
 * Sends the integrity report to the authorizer, signed with the report key
 * of this installation, so a change to the installation shows up on the
 * vendor's side. The signature keeps strangers out. It cannot make the
 * report more trustworthy than the code that builds it, see
 * docs/integrity-report.md. The command never stops the application: every
 * failure is logged and ends in an exit code.
 */
final class ReportCommand extends Command
{
    protected $signature = 'platform-authorizer:report {--dry-run : Print the facts of the report without sending anything}';

    protected $description = 'Send the integrity report of this installation to the authorizer';

    public function handle(): int
    {
        try {
            if ($this->option('dry-run')) {
                return $this->dryRun();
            }

            $store = $this->laravel->make(ReportKeyStore::class);

            if (! $store->isEnrolled()) {
                Log::warning('Platform authorizer report key not enrolled', ['endpoint' => 'reports.write']);
                $this->components->error('No report was sent: the report key is enrolled the next time the vendor opens the platform panel.');

                return self::FAILURE;
            }

            $signed = $store->sign($this->laravel->make(ReportBuilder::class)->build()->payload);

            try {
                $this->laravel->make(AuthorizerClient::class)->sendReport($signed);
            } catch (ReportKeyRefusedException) {
                // The client has logged the status. The key is enrolled again
                // the next time the vendor opens the platform panel.
                $store->markNotEnrolled();
                $this->components->error('The authorizer did not accept the report key. It is enrolled again the next time the vendor opens the platform panel.');

                return self::FAILURE;
            }
        } catch (InvalidConfigurationException $exception) {
            Log::error('Platform authorizer configuration is invalid', ['setting' => $exception->setting]);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } catch (AuthorizerUnavailableException) {
            // The client has logged what happened.
            $this->components->error('The integrity report was not delivered.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            Log::warning('Platform authorizer report failed', ['endpoint' => 'reports.write', 'exception' => $exception::class]);
            $this->components->error('The integrity report could not be built or sent.');

            return self::FAILURE;
        }

        $this->components->info('Integrity report sent.');

        return self::SUCCESS;
    }

    /**
     * @throws InvalidConfigurationException
     */
    private function dryRun(): int
    {
        $report = $this->laravel->make(ReportBuilder::class)->build();

        $this->table(['Fact', 'Value'], array_map(fn (string $key, string $value): array => [$key, $value], array_keys($report->facts), $report->facts));
        $this->components->info('Dry run, nothing was sent ('.strlen($report->payload).' bytes before signing).');

        return self::SUCCESS;
    }
}
