<?php

namespace CasSystem\LaravelClient\Support;

use CasSystem\LaravelClient\Services\CasAuthService;
use Illuminate\Http\Request;

/**
 * The reply to somebody who cannot be signed in.
 *
 * It never redirects: the next page may start the sign-in again, and One System
 * sends the same person straight back.
 *
 * @internal
 */
final class Refusal
{
    const INVALID_TOKEN = 'Invalid or expired authentication token';
    const PROBLEM_HERE = 'You could not be signed in because of a problem on this site.';

    public static function reply(Request $request, int $status, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message], $status);
        }

        $retryUrl = app(CasAuthService::class)->getLoginUrl();

        // The address of this page can hold a token that still works.
        return response()->view('cas-client::refused', compact('message', 'retryUrl'), $status, [
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
