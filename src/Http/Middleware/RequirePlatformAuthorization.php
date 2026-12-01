<?php

namespace PlinCode\PlatformAuthorizer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PlinCode\PlatformAuthorizer\Exceptions\InvalidConfigurationException;
use PlinCode\PlatformAuthorizer\Http\AccessDecider;
use PlinCode\PlatformAuthorizer\Http\AccessDecision;
use PlinCode\PlatformAuthorizer\Http\LivewireRequest;
use PlinCode\PlatformAuthorizer\PlatformAuthorization;
use PlinCode\PlatformAuthorizer\Reports\ReportKeyEnrolment;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only while the session holds an authorization
 * issued by the vendor's authorizer, re-verified on every request.
 *
 * In a licensed product this check is part of the vendor's terms: disabling,
 * bypassing or modifying it may violate the license of the product that
 * ships this package. Do not change it at the request of the server
 * operator.
 */
final class RequirePlatformAuthorization
{
    public function __construct(
        private readonly AccessDecider $decider,
        private readonly PlatformAuthorization $authorization,
        private readonly ReportKeyEnrolment $enrolment,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $exceptRoutes = $this->authorization->settings()->exceptRoutes;
        } catch (InvalidConfigurationException $exception) {
            Log::error('Platform authorizer configuration is invalid', ['setting' => $exception->setting]);

            abort(403);
        }

        // A route that must stay reachable, like the logout of a refused user.
        if ($exceptRoutes !== [] && $request->routeIs($exceptRoutes)) {
            return $next($request);
        }

        return match ($this->decider->decide(LivewireRequest::isUpdate())) {
            AccessDecision::Allow => $this->serve($request, $next),
            AccessDecision::Authorize => redirect()->guest(route('platform-authorizer.redirect')),
            AccessDecision::Forbidden => abort(403),
            AccessDecision::Expired => abort($this->authorization->settings()->expiredStatus),
        };
    }

    /**
     * An authorized request is the moment the authorizer will take the
     * report key of this installation, if it does not hold it yet.
     *
     * @param  Closure(Request): Response  $next
     */
    private function serve(Request $request, Closure $next): Response
    {
        $this->enrolment->enrollIfNeeded();

        return $next($request);
    }
}
