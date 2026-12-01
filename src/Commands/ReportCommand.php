<?php

namespace PlinCode\PlatformAuthorizer\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PlinCode\PlatformAuthorizer\Client\AuthorizerClient;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizerUnavailableException;
use PlinCode\PlatformAuthorizer\Exceptions\InvalidConfigurationException;
use PlinCode\PlatformAuthorizer\Reports\ReportBuilder;
use Throwable;

/**
 * Sends the integrity report to the authorizer, so a change to this
 * installation shows up on the vendor's side. The report cannot be trusted
 * more than the code that builds it, see docs/integrity-report.md. It never
 * stops the application: every failure is logged and ends in an exit code.
 */
final class ReportCommand extends Command
{
    protected $signature = 'platform-authorizer:report {--dry-run : Print the facts of the report without sending anything}';

    protected $description = 'Send the integrity report of this installation to the authorizer';

    public function handle(): int
    {
        try {
            $report = $this->laravel->make(ReportBuilder::class)->build();

            if ($this->option('dry-run')) {
                $this->table(['Fact', 'Value'], array_map(fn (string $key, string $value): array => [$key, $value], array_keys($report->facts), $report->facts));
                $this->components->info('Dry run, nothing was sent ('.strlen($report->body).' bytes).');

                return self::SUCCESS;
            }

            $this->laravel->make(AuthorizerClient::class)->sendReport($report->body);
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
}
