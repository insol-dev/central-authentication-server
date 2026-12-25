<?php

namespace CasSystem\LaravelClient\Services;

use CasSystem\LaravelClient\Support\EventLog;
use CasSystem\LaravelClient\Support\UrlToken;
use CasSystem\LaravelClient\Support\UserCache;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

class CasAuthService
{
    const DEFAULT_TIMEOUT = 30;

    protected $config;
    protected $httpClient;

    public function __construct(array $config)
    {
        $this->config = $config;
        $timeout = $config['timeout'] ?? null;

        $this->httpClient = new Client([
            // Guzzle takes 0 for "no limit".
            'timeout' => is_numeric($timeout) && $timeout > 0 ? (float) $timeout : self::DEFAULT_TIMEOUT,
            // The next address would get the token and the client secret.
            'allow_redirects' => false,
            'verify' => $config['verify_ssl'] ?? true,
            'http_errors' => false,
        ]);
    }

    /**
     * Generate SSO login URL
     */
    public function getLoginUrl(?string $returnUrl = null): string
    {
        $params = [
            'client_id' => $this->config['client_id'],
            'response_type' => 'token',
            'redirect_uri' => $returnUrl ?: $this->config['callback_url'],
        ];

        // The /sso/login redirect is followed by the END USER'S BROWSER, so it
        // must use the PUBLIC, browser-reachable CAS base when one is configured
        // (split-horizon deploys: the browser cannot reach the internal back-
        // channel host used for token validation). Falls back to server_url so
        // single-url setups keep working unchanged. Only the login URL uses this;
        // all server-to-server calls below keep using server_url.
        $loginBaseUrl = ($this->config['public_url'] ?? null) ?: $this->config['server_url'];

        return $loginBaseUrl . '/sso/login?' . http_build_query($params);
    }

    /**
     * Generate SSO Token using Client Credentials for a specific user
     * Enhanced security: Uses client_id + client_secret + username instead of password
     *
     * Use the returned token at once and do not store it.
     */
    public function generateSSOToken(string $username): ?array
    {
        $reply = $this->askAsClient('/api/sso/token', ['username' => $username]);

        return isset($reply['token']) ? $reply : null;
    }

    /**
     * Validate SSO token with CAS server using Client Credentials
     * Enhanced security: Uses client_id + client_secret instead of username/password
     *
     * This always asks the server, which accepts a token once. Everything but a
     * clear yes gives null. The token has no further use: do not store it.
     *
     * If the token is in the URL of the current request, it is taken out of
     * there, because Laravel stores that URL in the session.
     */
    public function validateToken(string $token): ?array
    {
        UrlToken::hide($token);

        $reply = $this->askAsClient('/api/sso/validate', ['token' => $token]);

        if ($reply === null) {
            return null;
        }

        $user = $reply['user'] ?? null;

        if (($reply['valid'] ?? null) !== true || ! $this->isUser($user)) {
            EventLog::warning('The CAS server did not confirm a token');

            return null;
        }

        $this->cache()->put(UserCache::key($token), $user);

        return $user;
    }

    private function isUser($user): bool
    {
        $isText = function ($value) {
            return is_string($value) && trim($value) !== '';
        };

        return is_array($user)
            && (is_int($user['id'] ?? null) || $isText($user['id'] ?? null))
            && $isText($user['username'] ?? null);
    }

    /**
     * Get the user of a token that validateToken() has accepted, without asking
     * the server again. Always null unless cache.enabled is on.
     *
     * Do not sign anybody in with this: a token that was part of a URL may be
     * known to others.
     */
    public function getUserFromToken(string $token): ?array
    {
        return $this->cache()->user(UserCache::key($token));
    }

    /**
     * Logout from CAS server
     *
     * The token is only used to remove its user from the cache. It is not sent.
     */
    public function logout(?string $token = null): bool
    {
        if ($token) {
            $this->cache()->forget(UserCache::key($token));
        }

        return $this->post('/api/logout', ['headers' => ['Content-Type' => 'application/json']]) !== null;
    }

    /**
     * Send a request that proves who we are. Null unless the reply is JSON.
     */
    private function askAsClient(string $path, array $data): ?array
    {
        $timestamp = time();
        $data += ['client_id' => $this->config['client_id'], 'client_secret' => $this->config['client_secret']];
        $headers = ['X-Client-ID' => $data['client_id'], 'X-Timestamp' => $timestamp];

        if (($this->config['enable_signature_validation'] ?? false) && $this->signatureSecret() !== null) {
            $headers['X-Signature'] = $this->generateSignature('POST', $path, $data, $timestamp, (string) $data['client_id']);
        }

        $response = $this->post($path, ['headers' => $headers, 'json' => $data]);

        if ($response === null) {
            return null;
        }

        $reply = json_decode((string) $response->getBody(), true);

        if (! is_array($reply)) {
            EventLog::warning('The reply of the CAS server to ' . $path . ' is not JSON');

            return null;
        }

        return $reply;
    }

    /**
     * The reply of the server, or null if that is anything but a 200.
     *
     * @return \Psr\Http\Message\ResponseInterface|null
     */
    private function post(string $path, array $options)
    {
        try {
            $response = $this->httpClient->post($this->config['server_url'] . $path, $options);
        } catch (\Throwable $e) {
            EventLog::error('The CAS server gave no reply to ' . $path, $e);

            return null;
        }

        $status = $response->getStatusCode();

        if ($status >= 300 && $status < 400) {
            EventLog::warning(
                'The CAS server answered ' . $path . ' with a redirect, which is not followed. Set CAS_SERVER_URL to'
                . ' the address that answers the request itself.',
                ['status' => $status, 'target' => $this->targetOf($response->getHeaderLine('Location'))]
            );

            return null;
        }

        if ($status !== 200) {
            EventLog::warning('The CAS server refused ' . $path, ['status' => $status]);

            return null;
        }

        return $response;
    }

    /**
     * Scheme and host. The rest of the address can hold the token.
     */
    private function targetOf(string $location): string
    {
        try {
            $target = UriResolver::resolve(new Uri($this->config['server_url']), new Uri($location));
        } catch (\InvalidArgumentException $e) {
            return 'unknown';
        }

        return $location === '' ? 'unknown' : (string) (new Uri())
            ->withScheme($target->getScheme())->withHost($target->getHost())->withPort($target->getPort());
    }

    private function cache(): UserCache
    {
        return new UserCache($this->config['cache'] ?? []);
    }

    private function signatureSecret(): ?string
    {
        $secret = $this->config['signature_secret'] ?? null;

        // The default of older versions, which everybody knows. It may still be
        // in a published configuration.
        return $secret === '' || $secret === 'default-signature-secret' ? null : $secret;
    }

    /**
     * Generate HMAC signature for request
     */
    protected function generateSignature(string $method, string $uri, array $data, int $timestamp, string $clientId): string
    {
        $body = json_encode($data);
        $payload = implode('|', [
            $method,
            $uri,
            $body,
            $timestamp,
            $clientId
        ]);

        return 'sha256=' . hash_hmac('sha256', $payload, $this->signatureSecret());
    }

    /**
     * Check if user has specific role
     */
    public function userHasRole(array $user, string $role): bool
    {
        return in_array($role, $user['roles'] ?? []);
    }

    /**
     * Check if user has any of the specified roles
     */
    public function userHasAnyRole(array $user, array $roles): bool
    {
        $userRoles = $user['roles'] ?? [];
        return !empty(array_intersect($userRoles, $roles));
    }

    /**
     * Check if user has all specified roles
     */
    public function userHasAllRoles(array $user, array $roles): bool
    {
        $userRoles = $user['roles'] ?? [];
        return empty(array_diff($roles, $userRoles));
    }
}
