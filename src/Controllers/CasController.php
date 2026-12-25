<?php

namespace CasSystem\LaravelClient\Controllers;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use CasSystem\LaravelClient\Services\CasAuthService;
use CasSystem\LaravelClient\Support\CredentialCheck;
use CasSystem\LaravelClient\Support\EventLog;
use CasSystem\LaravelClient\Support\LocalAccounts;
use CasSystem\LaravelClient\Support\Refusal;
use CasSystem\LaravelClient\Support\SessionUser;
use CasSystem\LaravelClient\Support\UrlToken;
use CasSystem\LaravelClient\Support\UserCache;

class CasController extends Controller
{
    protected $casAuth;

    public function __construct(CasAuthService $casAuth)
    {
        $this->casAuth = $casAuth;
    }

    /**
     * Redirect to CAS login
     */
    public function login(Request $request): RedirectResponse
    {
        $returnUrl = $request->query('return_url');

        // One System always returns to the callback, which goes on from there.
        if ($request->hasSession() && $this->isOwnUrl($request, $returnUrl)) {
            $request->session()->put('url.intended', $returnUrl);
        }

        return redirect($this->casAuth->getLoginUrl());
    }

    /**
     * Everybody can write a link to the login page, so a return URL may only
     * name a page of this site.
     */
    private function isOwnUrl(Request $request, $url): bool
    {
        if (! is_string($url)) {
            return false;
        }

        $origin = $request->getSchemeAndHttpHost();

        if ($url === $origin) {
            return true;
        }

        $path = strpos($url, $origin . '/') === 0 ? substr($url, strlen($origin)) : $url;

        // Browsers read "//host" and "/\host" as another site, and drop tabs
        // and line breaks before they look.
        return preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1F\x7F]*\z#', $path) === 1;
    }

    /**
     * Handle CAS callback
     */
    public function callback(Request $request)
    {
        $session = $request->session();
        $token = UrlToken::take($request);
        $user = null;

        if ($token !== null) {
            // Ask the server even if the token is known: a token works only once.
            $user = $this->casAuth->validateToken($token);
            (new UserCache(config('cas-client.cache', [])))->forget(UserCache::key($token));
        }

        if (!$user) {
            // A browser may send the same request twice, and a return_url may
            // name this page.
            return SessionUser::get($session) && ! $request->expectsJson()
                ? $this->toRequestedPage()
                : Refusal::reply($request, 401, $token === null ? 'No authentication token provided' : Refusal::INVALID_TOKEN);
        }

        $login = null;

        if (config('cas-client.local_login', true)) {
            try {
                $accounts = new LocalAccounts();
                $account = $accounts->find($user) ?: $accounts->create($user);
                $login = $account ? $accounts->signIn($account) : null;

                if (! $login) {
                    return Refusal::reply($request, 403, $accounts->whyNot($user, $account));
                }
            } catch (\Throwable $e) {
                EventLog::error('Sign-in refused because the local login failed', $e);

                // The local login may have got half way.
                $session->invalidate();

                return Refusal::reply($request, 500, Refusal::PROBLEM_HERE);
            }
        }

        $session->regenerate(true);
        $session->forget('cas_token');
        $session->put('authenticated', true);
        SessionUser::put($session, $user, $login);

        // If this is an API request, return JSON
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'user' => $user,
                'token' => $token
            ]);
        }

        return $this->toRequestedPage()->with('success', 'Successfully logged in via CAS');
    }

    /**
     * Redirect to the URL the user originally intended to visit, or fall back to configured dashboard
     */
    private function toRequestedPage(): RedirectResponse
    {
        return redirect()->intended(config('cas-client.routes.user_dashboard', '/dashboard'));
    }

    /**
     * Get current user info
     */
    public function user(Request $request): JsonResponse
    {
        $user = SessionUser::get($request->session());

        if (!$user) {
            return response()->json(['error' => 'Not authenticated'], 401);
        }

        return response()->json([
            'user' => $user,
            'authenticated' => true
        ]);
    }

    /**
     * Logout from CAS
     */
    public function logout(Request $request)
    {
        $session = $request->session();
        $tokenHash = $session->get('cas_token_hash');

        // Also ends a login that is remembered in a cookie.
        if (Auth::guard() instanceof StatefulGuard) {
            Auth::logout();
        }

        $session->invalidate();
        $session->regenerateToken();

        if ($tokenHash) {
            (new UserCache(config('cas-client.cache', [])))->forget($tokenHash);
        }

        // Last, because the server may be slow or down.
        $this->casAuth->logout($request->bearerToken());

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'Logged out successfully']);
        }

        return redirect('/')->with('success', 'Logged out successfully');
    }

    /**
     * Validate credentials for CAS system (credential verification endpoint)
     * This endpoint is called by the CAS system to verify user credentials
     *
     * One System sends {username, password, validation_only: true} and accepts a
     * 2xx reply with "valid": true. Nobody is ever signed in here, and every
     * failure gets the same reply.
     */
    public function validateCredentials(Request $request): JsonResponse
    {
        if (! config('cas-client.credential_check.enabled', true)) {
            abort(404);
        }

        $username = $request->input('username');
        $password = $request->input('password');
        $username = is_string($username) ? $username : '';
        $password = is_string($password) ? $password : '';

        $failure = ['valid' => false, 'authenticated' => false, 'message' => 'Invalid credentials'];

        try {
            $check = app(CredentialCheck::class);

            if ($check->passes($username, $password, (string) $request->ip())) {
                return response()->json([
                    'valid' => true,
                    'authenticated' => true,
                    'message' => 'Credentials validated successfully'
                ]);
            }

            if ($seconds = $check->secondsToWait()) {
                return response()->json($failure, 429, ['Retry-After' => $seconds]);
            }
        } catch (\Throwable $e) {
            EventLog::error('The credential check failed', $e);
        }

        return response()->json($failure, 401);
    }
}
