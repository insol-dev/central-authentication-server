<?php

return [
    /*
    |--------------------------------------------------------------------------
    | CAS Server Configuration
    |--------------------------------------------------------------------------
    |
    | Configure your CAS server connection settings.
    | The server_url should point to your One System installation. Redirects are
    | not followed, because the next address would get your client secret. So
    | name the address that answers by itself, for example with https://.
    |
    */

    'server_url' => env('CAS_SERVER_URL', 'http://127.0.0.1:8001'),

    /*
    |--------------------------------------------------------------------------
    | Public (browser-facing) CAS Base URL
    |--------------------------------------------------------------------------
    |
    | Optional. PUBLIC base used ONLY to build the /sso/login redirect that the
    | end user's BROWSER follows. In split-horizon deployments the browser must
    | reach CAS at a public host while the app server reaches it at an internal
    | host (server_url, used for back-channel token validation). Leave empty to
    | fall back to server_url for single-url setups.
    |
    */

    'public_url' => env('CAS_PUBLIC_URL'),

    /*
    |--------------------------------------------------------------------------
    | Client System Credentials
    |--------------------------------------------------------------------------
    |
    | These credentials are registered in the CAS server for this client.
    | Uses client_id + client_secret for secure authentication.
    |
    */

    'client_id' => env('CAS_CLIENT_ID'),
    'client_secret' => env('CAS_CLIENT_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Callback Configuration
    |--------------------------------------------------------------------------
    |
    | URL where users will be redirected after CAS authentication.
    | Ideally this should be yourAPP_URL/cas/callback
    |
    | It must be the callback that is registered in One System. No other page
    | accepts a token from its URL. accept_token_on_any_url lets every page
    | behind the cas.auth middleware do so, as in versions up to 1.0.5. Leave it
    | off: a link to any of those pages can then sign a visitor in.
    |
    */

    'callback_url' => env('CAS_CALLBACK_URL', env('APP_URL') . '/cas/callback'),
    'accept_token_on_any_url' => env('CAS_ACCEPT_TOKEN_ON_ANY_URL', false),

    /*
    |--------------------------------------------------------------------------
    | Security Settings
    |--------------------------------------------------------------------------
    |
    | Keep verify_ssl on. Without it the client secret can be intercepted.
    |
    | One System ignores the two signature options: it checks no signatures, and
    | the client secret proves who you are. If there is a signature_secret,
    | requests carry the header X-Signature.
    |
    */

    'enable_signature_validation' => env('CAS_ENABLE_SIGNATURE_VALIDATION', true),
    'signature_secret' => env('CAS_SIGNATURE_SECRET'),
    'verify_ssl' => env('CAS_VERIFY_SSL', true),

    /*
    |--------------------------------------------------------------------------
    | HTTP Client Settings
    |--------------------------------------------------------------------------
    |
    | How many seconds a request to the CAS server may take. There is always a
    | limit: anything but a positive number means 30.
    |
    */

    'timeout' => env('CAS_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Route Configuration
    |--------------------------------------------------------------------------
    |
    | Configure CAS client routes and redirection targets.
    |
    */

    'routes' => [
        'enabled' => env('CAS_ROUTES_ENABLED', true),
        'prefix' => env('CAS_ROUTES_PREFIX', 'cas'),
        'middleware' => ['web'],

        // Where to go after a sign-in, unless the visitor asked for a page
        'user_dashboard' => env('CAS_USER_DASHBOARD', '/dashboard'),
    ],

    /*
    |--------------------------------------------------------------------------
    | User Management
    |--------------------------------------------------------------------------
    |
    | People are signed in to their account in your users table, which is found
    | by e-mail address. Sign-in fails if that is not possible. If you have no
    | users table, set local_login to false: then the session is all there is.
    |
    | For accounts that were linked by user name, One System sends the user name
    | in the e-mail field. That is refused, because it says nothing about whose
    | account it is. Only people whom an older version stored that way keep their
    | account. Set allow_username_as_email to true only if the email column of
    | your users table holds user names.
    |
    */

    'local_login' => env('CAS_LOCAL_LOGIN', true),
    'allow_username_as_email' => env('CAS_ALLOW_USERNAME_AS_EMAIL', false),

    'user' => [
        // Store a new row (name, e-mail address, random password) for everybody
        // who signs in and has no account yet. Set this to false to let in only
        // people who have one.
        'create_local_users' => env('CAS_CREATE_LOCAL_USERS', true),

        // The Eloquent model of these accounts. It must read the same accounts
        // as your default guard (config/auth.php): same connection, table and
        // key. If it is empty or no such class exists, the model of that guard
        // is used.
        'model' => env('CAS_USER_MODEL', 'App\Models\User'),

        // Not used.
        'defaults' => [
            'user_type' => 'Guest',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Credential Check
    |--------------------------------------------------------------------------
    |
    | POST /auth/validate tells whether a password belongs to an account in your
    | users table. One System asks this when a person links an account. Switch it
    | off if your users do not link accounts.
    |
    | Wrong passwords are counted until decay_seconds after the first one:
    |
    | - max_failures: from one IP address for one user name, or for one account
    | - max_failures_per_address: from one IP address
    | - max_failures_per_account: for one account, from all addresses
    |
    | All requests of One System come from one address, so do not set the second
    | limit too low. IPv6 addresses count by their first 64 bits. Behind a proxy,
    | configure Laravel's trusted proxies, or all visitors share one address.
    |
    */

    'credential_check' => [
        'enabled' => env('CAS_CREDENTIAL_CHECK_ENABLED', true),
        'max_failures' => 5,
        'max_failures_per_address' => 50,
        'max_failures_per_account' => 20,
        'decay_seconds' => 900, // 15 minutes
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | One System accepts a token once. Turn this on only if your API clients send
    | the same token in the header "Authorization: Bearer ..." with several
    | requests: then the user is kept in your cache under the SHA-256 of the
    | token, and the token works until the ttl is over. A sign-in in the browser
    | never uses the cache.
    |
    | Without max_entries the cache is off, whatever "enabled" says.
    |
    */

    'cache' => [
        'enabled' => env('CAS_CACHE_ENABLED', false),
        'ttl' => env('CAS_CACHE_TTL', 3600), // 1 hour
        'prefix' => 'cas_',
        'max_entries' => 1000, // the oldest are removed first
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | Failures are logged with a status code or the class of the error, never
    | with tokens, secrets or user data. They go to the default log channel of
    | your application; channel and level are not used.
    |
    */

    'logging' => [
        'enabled' => env('CAS_LOGGING_ENABLED', true),
        'channel' => env('CAS_LOG_CHANNEL', 'single'),
        'level' => env('CAS_LOG_LEVEL', 'info'),
    ],
];
