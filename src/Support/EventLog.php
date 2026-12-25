<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Support\Facades\Log;

/**
 * Everything the package writes to the log goes through here. Tokens, secrets,
 * user data and reply bodies must never be passed on; of an error only the
 * class and the code are written, because messages quote all of these.
 *
 * @internal
 */
final class EventLog
{
    public static function warning(string $message, array $context = [])
    {
        if (config('cas-client.logging.enabled', true)) {
            Log::warning($message, $context);
        }
    }

    public static function error(string $message, \Throwable $error)
    {
        if (config('cas-client.logging.enabled', true)) {
            Log::error($message, ['error' => get_class($error), 'code' => $error->getCode()]);
        }
    }
}
