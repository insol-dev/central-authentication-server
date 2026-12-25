<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/**
 * The user of One System in the session, under the name "cas_user".
 *
 * If this user was signed in to a local account, they count only as long as
 * exactly that account is signed in. The application can end that login without
 * knowing about this package.
 *
 * @internal
 */
final class SessionUser
{
    /**
     * @param array|null $login The id of the local account, and the guard that
     *                          it is signed in to. Without a guard, the account
     *                          only has to exist.
     */
    public static function put(Session $session, array $user, ?array $login = null)
    {
        $session->put(['cas_user' => $user, 'cas_local_login' => $login]);
    }

    /**
     * @return array|null
     */
    public static function get(Session $session)
    {
        $login = $session->get('cas_local_login');

        if ($login && ! self::isCurrent($login)) {
            $session->forget(['cas_user', 'cas_local_login', 'cas_token_hash', 'authenticated']);
        }

        return $session->get('cas_user');
    }

    private static function isCurrent(array $login): bool
    {
        if ($login['guard'] === null) {
            $account = (new LocalAccounts())->withId($login['id']);
        } else {
            // The application may have renamed the guard since the sign-in.
            $account = config('auth.guards.' . $login['guard']) ? Auth::guard($login['guard'])->user() : null;
        }

        return $account && (string) $account->getAuthIdentifier() === (string) $login['id'];
    }
}
