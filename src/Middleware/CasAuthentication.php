<?php

namespace CasSystem\LaravelClient\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use CasSystem\LaravelClient\Services\CasAuthService;
use CasSystem\LaravelClient\Support\EventLog;
use CasSystem\LaravelClient\Support\LocalAccounts;
use CasSystem\LaravelClient\Support\Refusal;
use CasSystem\LaravelClient\Support\SessionUser;
use CasSystem\LaravelClient\Support\UrlToken;
use CasSystem\LaravelClient\Support\UserCache;

class CasAuthentication
{
    protected $casAuth;

    public function __construct(CasAuthService $casAuth)
    {
        $this->casAuth = $casAuth;
    }

    /**
     * Handle an incoming request.
     *
     * API routes have no session. There the user is only known during the
     * request: $request->attributes->get('cas_user').
     */
    public function handle(Request $request, Closure $next, ?string $guard = null)
    {
        $session = $request->hasSession() ? $request->session() : null;
        $sessionUser = null;
        $urlToken = $this->acceptsTokenFromUrl($request) && UrlToken::isJwt($request->query('token'))
            ? UrlToken::take($request)
            : null;

        if ($session) {
            // Older versions kept the token here.
            $session->forget('cas_token');
            $sessionUser = SessionUser::get($session);
        }

        // 1. Check if user is already authenticated in Laravel session
        if (Auth::guard($guard)->check()) {
            return $this->pass($request, $next);
        }

        // 2. A new token counts more than the session of an earlier sign-in
        $bearerToken = ! $urlToken && UrlToken::isJwt($request->bearerToken()) ? $request->bearerToken() : null;
        $user = null;

        if ($urlToken) {
            $user = $this->casAuth->validateToken($urlToken);
            $this->cache()->forget(UserCache::key($urlToken));
        } elseif ($bearerToken) {
            $user = $this->userOfBearerToken($bearerToken);
        }

        if (! $user) {
            // Reloading a page sends the token in its URL a second time.
            if ($sessionUser && ! $bearerToken) {
                return $this->pass($request, $next);
            }

            return $urlToken
                ? Refusal::reply($request, 401, Refusal::INVALID_TOKEN)
                : $this->redirectToLogin($request);
        }

        // 3. Without this, a token would open the door for people whom the
        // callback turns away.
        $account = null;

        if (config('cas-client.local_login', true)) {
            try {
                $accounts = new LocalAccounts();
                $account = $accounts->find($user);
                $isWelcome = $account ? $accounts->isOpen($account) : $accounts->isCreatedFor($user);

                if (! $isWelcome) {
                    return Refusal::reply($request, 403, $accounts->whyNot($user, $account));
                }
            } catch (\Throwable $e) {
                EventLog::error('A token was refused because the search for the local account failed', $e);

                return Refusal::reply($request, 500, Refusal::PROBLEM_HERE);
            }
        }

        $request->attributes->set('cas_user', $user);

        if ($session) {
            if ($sessionUser !== $user) {
                $session->regenerate(true);
                SessionUser::put($session, $user, $account ? ['guard' => null, 'id' => $account->getAuthIdentifier()] : null);
            }

            if ($bearerToken && $this->cache()->isEnabled()) {
                // Tells logout which entry of the cache to remove.
                $session->put('cas_token_hash', UserCache::key($bearerToken));
            }
        }

        return $this->pass($request, $next);
    }

    private function pass(Request $request, Closure $next)
    {
        $response = $next($request);
        $this->forgetIgnoredToken($request);

        return $response;
    }

    /**
     * Laravel is about to store the address of this page in the session. A
     * token that nobody has used yet would still work there.
     */
    private function forgetIgnoredToken(Request $request)
    {
        if (UrlToken::isJwt($request->query('token'))) {
            UrlToken::take($request);
        }
    }

    /**
     * The only place where a cached answer signs somebody in.
     */
    private function userOfBearerToken(string $token): ?array
    {
        $cache = $this->cache();
        $key = UserCache::key($token);

        // Apps often start with several requests at the same time. The server
        // accepts their token once, so the others wait for the first.
        return $cache->userOfBearerToken($key) ?: $cache->oneAtATime($key, function () use ($cache, $key, $token) {
            $user = $cache->userOfBearerToken($key);

            if (! $user && $user = $this->casAuth->validateToken($token)) {
                $cache->put($key, $user, true);
            }

            return $user;
        });
    }

    private function cache(): UserCache
    {
        return new UserCache(config('cas-client.cache', []));
    }

    /**
     * Only the callback may accept a token from the URL. Otherwise every page
     * is a login page: a link to it can sign the visitor in as somebody else.
     */
    private function acceptsTokenFromUrl(Request $request): bool
    {
        $callback = config('cas-client.callback_url');

        return config('cas-client.accept_token_on_any_url', false)
            || ($callback && $this->path($callback) === $this->path($request->url()));
    }

    private function path(string $url): string
    {
        return rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    protected function redirectToLogin(Request $request)
    {
        $this->explainIgnoredToken($request);
        $this->forgetIgnoredToken($request);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // The callback leads back to this page.
        if ($request->hasSession() && $request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect($this->casAuth->getLoginUrl());
    }

    /**
     * An integration whose registered callback is not CAS_CALLBACK_URL goes
     * round in circles. Say why.
     */
    private function explainIgnoredToken(Request $request)
    {
        if (UrlToken::isJwt($request->query('token')) && ! $this->acceptsTokenFromUrl($request)) {
            EventLog::warning(
                'Ignored a token in the URL of a page that is not the callback. Set CAS_CALLBACK_URL to the callback'
                . ' that is registered in One System, or CAS_ACCEPT_TOKEN_ON_ANY_URL=true to accept tokens everywhere.',
                ['route' => optional($request->route())->uri()]
            );
        }
    }
}
