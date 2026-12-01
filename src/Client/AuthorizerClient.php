<?php

namespace PlinCode\PlatformAuthorizer\Client;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationExpiredException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizationRejectedException;
use PlinCode\PlatformAuthorizer\Exceptions\AuthorizerUnavailableException;
use PlinCode\PlatformAuthorizer\Exceptions\ReportKeyRefusedException;
use PlinCode\PlatformAuthorizer\Settings;

/**
 * Talks to the vendor's authorizer. Every call has a short timeout and none
 * is retried, so a slow or absent authorizer means access denied, never a
 * hanging request. None follows a redirect, so the assertion sent as bearer
 * never leaves the configured host. Log context holds an endpoint name and a
 * status code and nothing else: no assertion, nonce, email or response body.
 */
final class AuthorizerClient
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * Where the browser goes to start a round trip.
     */
    public function authorizeUrl(string $nonce): string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $nonce) !== 1) {
            throw new InvalidArgumentException('The nonce must be 64 lowercase hexadecimal characters.');
        }

        return $this->settings->url.'/v1/authorize?'.http_build_query([
            'product' => $this->settings->product,
            'installation' => $this->settings->installation,
            'nonce' => $nonce,
        ]);
    }

    /**
     * The token of the latest manifest, or null when the authorizer has none
     * for this installation yet.
     *
     * @throws AuthorizerUnavailableException
     */
    public function fetchManifest(): ?string
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request->get('/v1/flags/'.rawurlencode($this->settings->installation)), 'flags.read');

        if ($response->status() === 404) {
            return null;
        }

        return $this->manifestFrom($response, 'flags.read');
    }

    /**
     * Asks the authorizer to sign a new flag set, presenting the assertion of
     * the current session as bearer, and returns the new manifest token.
     *
     * @param  array<array-key, bool>  $flags  PHP turns a name made of digits into an integer key
     *
     * @throws AuthorizationExpiredException
     * @throws AuthorizationRejectedException
     * @throws AuthorizerUnavailableException
     */
    public function writeFlags(string $assertion, array $flags): string
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withToken($assertion)
            ->post('/v1/flags', [
                'installation' => $this->settings->installation,
                // A PHP array that is empty or has the names 0, 1, 2... would be
                // sent as a list, which the authorizer refuses: the flag set
                // is a JSON object.
                'flags' => array_is_list($flags) ? (object) $flags : $flags,
            ]), 'flags.write');

        $this->refuseBearer($response, 'flags.write', 'Platform authorizer refused a flag write');

        return $this->manifestFrom($response, 'flags.write');
    }

    /**
     * Gives the authorizer the public key this installation signs its
     * reports with, presenting the assertion of the current session as
     * bearer like a flag write does. Only a 204 counts as stored.
     *
     * @throws AuthorizationExpiredException
     * @throws AuthorizationRejectedException
     * @throws AuthorizerUnavailableException
     */
    public function enrollReportKey(string $assertion, string $publicKey): void
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withToken($assertion)
            ->put('/v1/installations/'.rawurlencode($this->settings->installation).'/report-key', ['public_key' => $publicKey]), 'report_key.write');

        $this->refuseBearer($response, 'report_key.write', 'Platform authorizer refused the report key');

        if ($response->status() !== 204) {
            Log::warning('Platform authorizer answered unexpectedly', ['endpoint' => 'report_key.write', 'status' => $response->status()]);

            throw new AuthorizerUnavailableException;
        }
    }

    /**
     * What a call made with an assertion as bearer does when the authorizer
     * does not accept the assertion: an expired one is told apart, so the
     * page can offer to start over, and every other refusal is logged.
     *
     * @throws AuthorizationExpiredException
     * @throws AuthorizationRejectedException
     */
    private function refuseBearer(Response $response, string $endpoint, string $message): void
    {
        if ($response->status() === 401 && $response->json('error') === 'expired') {
            throw new AuthorizationExpiredException($this->settings->expiredStatus);
        }

        if ($response->status() === 401 || $response->status() === 403) {
            Log::warning($message, ['endpoint' => $endpoint, 'status' => $response->status()]);

            throw new AuthorizationRejectedException;
        }
    }

    /**
     * Sends the integrity report, a compact JWS signed with the report key
     * of this installation. Only a 204 counts as delivered. A 409 (no key
     * enrolled) or a 401 (a signature the authorizer does not accept) say
     * the key has to be enrolled again.
     *
     * @throws ReportKeyRefusedException
     * @throws AuthorizerUnavailableException
     */
    public function sendReport(string $signedReport): void
    {
        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withBody($signedReport, 'application/jose')
            ->post('/v1/reports/'.rawurlencode($this->settings->installation)), 'reports.write');

        if ($response->status() === 204) {
            return;
        }

        if ($response->status() === 401 || $response->status() === 409) {
            Log::warning('Platform authorizer did not accept the report key', ['endpoint' => 'reports.write', 'status' => $response->status()]);

            throw new ReportKeyRefusedException($response->status());
        }

        Log::warning(
            $response->status() === 404 ? 'Platform authorizer does not know this installation' : 'Platform authorizer answered unexpectedly',
            ['endpoint' => 'reports.write', 'status' => $response->status()],
        );

        throw new AuthorizerUnavailableException;
    }

    private function manifestFrom(Response $response, string $endpoint): string
    {
        $manifest = $response->successful() ? $response->json('manifest') : null;

        if (! is_string($manifest) || $manifest === '') {
            Log::warning('Platform authorizer answered unexpectedly', ['endpoint' => $endpoint, 'status' => $response->status()]);

            throw new AuthorizerUnavailableException;
        }

        return $manifest;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws AuthorizerUnavailableException
     */
    private function send(callable $call, string $endpoint): Response
    {
        $request = Http::baseUrl($this->settings->url)
            ->timeout($this->settings->timeout)
            ->connectTimeout($this->settings->timeout)
            // A redirect would carry the bearer to whatever host it names.
            ->withoutRedirecting()
            ->acceptJson();

        try {
            $response = $call($request);
        } catch (ConnectionException) {
            Log::warning('Platform authorizer unreachable', ['endpoint' => $endpoint]);

            throw new AuthorizerUnavailableException;
        }

        if ($response->status() === 429 || $response->status() === 400 || $response->serverError() || $response->redirect()) {
            Log::warning('Platform authorizer unavailable', ['endpoint' => $endpoint, 'status' => $response->status()]);

            throw new AuthorizerUnavailableException;
        }

        return $response;
    }
}
