<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Http\Request;

/**
 * The ?token= of a request.
 *
 * @internal
 */
final class UrlToken
{
    /**
     * One System sends JWTs. A page can use the same parameter, and an API the
     * same header, for something of its own.
     */
    public static function isJwt($value): bool
    {
        return is_string($value) && preg_match('/^[\w-]+\.[\w-]+\.[\w-]+\z/', $value) === 1;
    }

    /**
     * Read the token and take it out of the address of the request, because
     * Laravel keeps that address in the session as the previous page.
     */
    public static function take(Request $request): ?string
    {
        $token = $request->query('token');

        if (! is_string($token) || $token === '') {
            return null;
        }

        $query = $request->query->all();
        unset($query['token']);
        $request->server->set('QUERY_STRING', http_build_query($query));

        return $token;
    }

    /**
     * The same for a $token that somebody else has read from the current
     * request.
     */
    public static function hide(string $token)
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($request && $request->query('token') === $token) {
            self::take($request);
        }
    }
}
