<?php

namespace PlinCode\PlatformAuthorizer\Reports;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PlinCode\PlatformAuthorizer\Client\AuthorizerClient;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationExpiredException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationRejectedException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizerUnavailableException;
use PlinCode\PlatformAuthorizer\Exceptions\InvalidConfigurationException;
use PlinCode\PlatformAuthorizer\PlatformAuthorization;
use Throwable;

/**
 * Gets the public key of the installation onto the authorizer. The
 * authorizer only takes a key from a request that carries the assertion of
 * an authorized platform session, so it can only happen while the vendor is
 * in the panel.
 *
 * It never gets in the way of the panel: a failure is logged and the next
 * authorized request tries again, at most once every few minutes so a
 * refusing or absent authorizer is not asked on every request. Everything
 * is resolved on demand, so a configuration that cannot be used does not
 * stop the caller before it starts.
 */
final class ReportKeyEnrolment
{
    private const int RETRY_AFTER_SECONDS = 300;

    public function __construct(private readonly Container $container) {}

    /**
     * Enrols the key when the authorizer is not known to hold it yet.
     *
     * @param  bool  $retryNow  true right after the vendor has authorized, when the assertion is brand new and a recent failure says nothing about it
     */
    public function enrollIfNeeded(bool $retryNow = false): void
    {
        try {
            $authorization = $this->container->make(PlatformAuthorization::class);
            $assertion = $authorization->assertion();

            if ($assertion === null) {
                return;
            }

            $store = $this->container->make(ReportKeyStore::class);

            if ($store->isEnrolled()) {
                return;
            }

            $attempt = 'platform-authorizer:report-key-enrolment:'.$authorization->settings()->installation;

            if (! $retryNow && Cache::has($attempt)) {
                return;
            }

            try {
                $this->container->make(AuthorizerClient::class)->enrollReportKey($assertion, $store->publicKey());
            } catch (Throwable $exception) {
                // Whatever went wrong, leave the authorizer alone for a while.
                Cache::put($attempt, true, self::RETRY_AFTER_SECONDS);

                throw $exception;
            }

            Cache::forget($attempt);
            $store->markEnrolled();
        } catch (AuthorizationExpiredException) {
            Log::warning('Platform authorizer refused the report key', ['endpoint' => 'report_key.write', 'status' => 401]);
        } catch (AuthorizationRejectedException|AuthorizerUnavailableException) {
            // The client has logged what the authorizer answered.
        } catch (InvalidConfigurationException $exception) {
            Log::error('Platform authorizer configuration is invalid', ['setting' => $exception->setting]);
        } catch (Throwable $exception) {
            Log::warning('Platform authorizer report key enrolment failed', ['endpoint' => 'report_key.write', 'exception' => $exception::class]);
        }
    }
}
