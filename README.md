# Laravel CAS Client Package

A Laravel package for single sign-on with **One System** (the CAS server). It signs people in to their account in your application and protects your routes.

## Requirements

- PHP `^7.3 | ^8.0`
- Laravel `^7.0 | ^8.0 | ^9.0 | ^10.0 | ^11.0 | ^12.0 | ^13.0`
- `guzzlehttp/guzzle ^6.3 | ^7.0` (installed automatically)

Composer 2.9 and newer refuse versions with known vulnerabilities. In December 2026 that leaves Laravel 12 and 13 for new installations. Applications with an older Laravel can still update this package.

## Features

- 🔐 **Secure SSO Authentication** - JWT token-based authentication
- 👥 **Role-Based Access Control** - Middleware for roles that your application adds
- 🔧 **Easy Configuration** - Environment-based setup
- 📝 **Logging** - failures, without tokens or personal data
- 🎯 **Laravel Integration** - Native Laravel guards and middleware

## Installation

### 1. Install via Composer

```bash
composer require insol-dev/central-authentication-server
```

### 2. Run the Installer (recommended)

```bash
php artisan cas:install
```

The installer publishes `config/cas-client.php` and adds missing `CAS_*` keys to your `.env`. It asks before it replaces an existing config file and before it changes `.env`, and it never prints values. With `--no-interaction` it keeps an existing config file and adds the missing keys. It touches no other file.

The package adds **no** tables or columns, so there is no migration to run. If you used version 1.0.5 or older, read [Upgrading](#upgrading) first.

Prefer to do it by hand? Publish just the config with the `cas-client-config` tag:

```bash
php artisan vendor:publish --tag=cas-client-config
```

### 3. Configure Environment Variables

Add the following to your `.env` file. The `client_id` / `client_secret` are issued when you register this client in **One System** — store the secret server-side only, never in browser code:

```env
# One System (CAS) server
CAS_SERVER_URL=http://127.0.0.1:8001
CAS_CLIENT_ID=your_client_id
CAS_CLIENT_SECRET=your_client_secret
CAS_CREATE_LOCAL_USERS=true

# Callback the browser is sent back to after login. It must be the callback
# that is registered in One System.
CAS_CALLBACK_URL=https://yourapp.com/cas/callback
```

Write switches as `true` or `false`. Laravel reads `on`, `off`, `yes` and `no` as text, and any text counts as true.

## Quick Start

### 1. Protect Routes with Middleware

The service provider auto-registers two middleware aliases: `cas.auth` and `cas.role`.

```php
// In routes/web.php

// Any authenticated CAS user
Route::middleware(['cas.auth'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/profile', [ProfileController::class, 'show']);
});
```

One System does not send roles, so `cas.role` needs some code of yours first. See [CasRole Middleware](#casrole-middleware).

### 2. Sign In and Out

The package registers these routes, so you need no controller of your own:

| Route | What it does |
| --- | --- |
| `GET /cas/login` (`cas.login`) | Sends the visitor to One System. With `?return_url=/reports` they go to that page of your site afterwards. |
| `GET /cas/callback` (`cas.callback`) | Checks the token, signs the visitor in, goes to the page they asked for, or else to `CAS_USER_DASHBOARD` |
| `POST /cas/logout` (`cas.logout`) | Ends the session in your application, see [Sign-Out](#sign-out) |
| `GET /cas/user` (`cas.user`) | The signed-in user as JSON |
| `POST /auth/validate` | [Credential check](#credential-check) |

At sign-in the package looks for the visitor's account by e-mail address, ignoring capitals. It uses the model `App\Models\User`, or the one that `CAS_USER_MODEL` names. If there is no such class, it uses the model of your default guard in `config/auth.php`:

- There is an account: the visitor is signed in to it with `Auth::login()`. The account is not changed.
- There is none, and `CAS_CREATE_LOCAL_USERS` is `true` (the default): a new account is stored.
- There is none, and `CAS_CREATE_LOCAL_USERS` is `false`: sign-in fails.
- One System sent no e-mail address: sign-in fails. This also happens if the person linked their account by user name, see [Linked Accounts](#linked-accounts). They should link it by e-mail address. Only those whom version 1.0.5 or older stored with the user name as `email` keep that account.
- The account is closed, because it is marked as deleted (`SoftDeletes`), because your user provider does not return it, or because your code signs it out again at once: sign-in fails.
- Something goes wrong, for example a required column of your `users` table has no default value: sign-in fails, and the log names the class of the error.

If your application has no `users` table, set `CAS_LOCAL_LOGIN=false`. Then the session is all there is.

If sign-in fails, the visitor sees a page with the reason and a link to try again. To use a page of your own, run `php artisan vendor:publish --tag=cas-client-views` and change `resources/views/vendor/cas-client/refused.blade.php`. It gets `$message` and `$retryUrl`. Do not redirect from there to a page behind `cas.auth`. That page starts the sign-in again, and One System sends the visitor straight back.

#### Accounts With an Unconfirmed Address

If people can register in your application without confirming their e-mail address, somebody can create an account with the address of another person. When that person signs in through One System for the first time, they get this account, and whoever created it still knows its password.

To prevent this, let your User model implement Laravel's `MustVerifyEmail`. As long as an address is not confirmed, each sign-in through One System then gives the account a new random password and ends remembered logins. Sessions are ended too if they are stored in the database, including the person's own on other devices. Sessions in files or in Redis stay valid, unless you use Laravel's `AuthenticateSession` middleware. API tokens stay valid in any case.

#### Sign-Out

Signing out of your application does not end the session at One System. To end that too, send the browser to `{CAS_SERVER_URL}/auth/logout`, where the person confirms it.

`cas_user` in the session belongs to the local account that was signed in. If that login ends, for example because the account was deleted or somebody else signs in, `cas.auth` and `cas.role` remove `cas_user`. A person who came with a token is not signed in to their account. For them, `cas_user` ends when the account is closed or deleted. Other pages do not check this. If your application has a sign-out of its own, call `$request->session()->invalidate()` there.

#### Manual Authentication

If you prefer a controller of your own:

```php
use CasSystem\LaravelClient\Facades\CasClient;

class AuthController extends Controller
{
    public function login()
    {
        return redirect(CasClient::getLoginUrl());
    }

    public function callback(Request $request)
    {
        $token = $request->query('token');
        $user = is_string($token) ? CasClient::validateToken($token) : null;

        // Do not redirect to login() here. One System would send the visitor
        // straight back.
        abort_if(! $user, 401, 'Authentication failed');

        // A new session id, in case somebody knows the old one. Do not store the
        // token: it has done its work.
        $request->session()->regenerate(true);
        $request->session()->put(['cas_user' => $user, 'authenticated' => true]);

        // The page that cas.auth has remembered, or else the dashboard.
        return redirect()->intended(route('dashboard'))->with('success', 'Login successful');
    }

    // Use a POST route for this.
    public function logout(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/')->with('success', 'Logged out successfully');
    }
}
```

This signs nobody in to an account of your application. If you add that, recognise people by `$user['id']`, which never changes, and read [Linked Accounts](#linked-accounts) first.

### 3. Access User Data

```php
// In your controllers
public function dashboard(Request $request)
{
    $user = session('cas_user');
    $username = $user['username'];
    $email = $user['email'];
    
    return view('dashboard', compact('user', 'username', 'email'));
}
```

### 4. Blade Templates

```blade
{{-- In your Blade templates --}}
@if(session('authenticated'))
    <div class="user-info">
        <h3>Welcome, {{ session('cas_user.username') }}</h3>
        <p>Email: {{ session('cas_user.email') }}</p>
    </div>
    
    <form method="POST" action="{{ route('cas.logout') }}">
        @csrf
        <button type="submit" class="btn btn-danger">Logout</button>
    </form>
@else
    <a href="{{ route('cas.login') }}" class="btn btn-primary">Sign in with One System</a>
@endif
```

## Configuration

### Environment Variables

```env
# Required Settings
CAS_SERVER_URL=http://127.0.0.1:8001              # One System (CAS) server URL
CAS_CLIENT_ID=your_client_id                      # Your registered client ID
CAS_CLIENT_SECRET=your_client_secret              # Client secret (server-side only)

# Callback Configuration
CAS_CALLBACK_URL=https://yourapp.com/cas/callback # Where the server redirects after login

# Local Accounts
CAS_LOCAL_LOGIN=true                              # Sign people in to their account in your users table
CAS_CREATE_LOCAL_USERS=true                       # Store an account for people who have none
CAS_USER_MODEL=App\Models\User                    # Empty: the model of your default guard
CAS_ALLOW_USERNAME_AS_EMAIL=false                 # Your email column holds user names

# Security Settings
CAS_VERIFY_SSL=true                               # Verify SSL certificates. Keep this on.
CAS_CREDENTIAL_CHECK_ENABLED=true                 # Let One System check passwords when accounts are linked
CAS_ACCEPT_TOKEN_ON_ANY_URL=false                 # Accept ?token= on every page behind cas.auth. Keep this off.

# Optional Settings
CAS_TIMEOUT=30                                    # Longest time for a request to One System (seconds)
CAS_USER_DASHBOARD=/dashboard                     # Where to go after login, unless a page was asked for
CAS_ROUTES_ENABLED=true                           # Register the package's routes
CAS_CACHE_ENABLED=false                           # Accept the same bearer token more than once
CAS_CACHE_TTL=3600                                # For how long (seconds)
CAS_LOGGING_ENABLED=true                          # Log failures
CAS_ENABLE_SIGNATURE_VALIDATION=true              # Ignored by One System, see "Request Signatures"
CAS_SIGNATURE_SECRET=                             # Ignored by One System
```

The model must read the same accounts as the model of your default guard in `config/auth.php`: same connection, table and key. Otherwise nobody can sign in, and the log says why. If your default guard does not use the table of `App\Models\User`, write `CAS_USER_MODEL=` with nothing after it. Then the package takes the model of that guard.

Requests to One System do not follow redirects, because the next address would get your client secret. If the log says that One System answered with a redirect, set `CAS_SERVER_URL` to the address that it names, usually the one with `https://`.

### Advanced Configuration

Some options are only in `config/cas-client.php`, where every option is explained:

```php
return [
    // Limits of the credential check
    'credential_check' => [
        'enabled' => env('CAS_CREDENTIAL_CHECK_ENABLED', true),
        'max_failures' => 5,              // per IP address and user name or account
        'max_failures_per_address' => 50, // per IP address
        'max_failures_per_account' => 20, // per account, from all addresses
        'decay_seconds' => 900,
    ],

    // Route configuration — package routes auto-registered under this prefix
    'routes' => [
        'enabled' => env('CAS_ROUTES_ENABLED', true),
        'prefix' => env('CAS_ROUTES_PREFIX', 'cas'),
        'middleware' => ['web'],
        'user_dashboard' => env('CAS_USER_DASHBOARD', '/dashboard'),
    ],

    // Bearer tokens that may be used more than once
    'cache' => [
        'enabled' => env('CAS_CACHE_ENABLED', false),
        'ttl' => env('CAS_CACHE_TTL', 3600),
        'prefix' => 'cas_',
        'max_entries' => 1000,
    ],

    // ...
];
```

## Middleware

### CasAuthentication Middleware

Protects routes requiring CAS authentication:

```php
Route::middleware(['cas.auth'])->group(function () {
    Route::get('/protected', [Controller::class, 'method']);
});
```

A visitor who is not signed in goes to the login page and returns to the page they asked for, or gets a 401 if they asked for JSON. A `?token=` in the URL is only accepted by `/cas/callback` and on the page that `CAS_CALLBACK_URL` names.

API routes can be called with the SSO token in a header, `Authorization: Bearer <token>`. They have no session, so read the user from the request:

```php
Route::middleware(['api', 'cas.auth'])->get('/api/me', function (Request $request) {
    return $request->attributes->get('cas_user');
});
```

The package only looks at tokens that have the form of a One System token. Others, for example of Laravel Sanctum, are left to your application.

One System accepts a token once, so a second request with the same token gets a 401. If your API clients need the token for several requests, set `CAS_CACHE_ENABLED=true`: it then works for `CAS_CACHE_TTL` seconds. Whoever has the token can use it during that time. Requests that arrive together with a new token wait for the first of them. This needs a cache store with locks, which the `file` store has since Laravel 8; without locks, some of them may get a 401.

A bearer token does not sign anybody in to a local account and does not create one. But the package looks for the account, as at sign-in:

- It finds one: the request gets through. If your user provider does not return the account, or if it is marked as deleted (`SoftDeletes`), the reply is a 403.
- It finds none: the request gets through if the person would get an account at the sign-in, so if `CAS_CREATE_LOCAL_USERS` is `true` and One System sent an e-mail address. Otherwise the reply is a 403. The package cannot find an account that your model hides with a global scope of your own.
- The accounts cannot be read, for example because there is no `users` table: the reply is a 500. If you have no such table, set `CAS_LOCAL_LOGIN=false`. Then the package does not look for accounts.

There is no `Login` event here. If you close accounts with a listener for that event, check the account in a middleware of your own as well.

### CasRole Middleware

Protects routes requiring specific roles.

One System does not send roles. Role checks refuse everybody unless your application adds a role to the user itself. Do this in a middleware of your own that runs between `cas.auth` and `cas.role`:

```php
// app/Http/Middleware/AddRoles.php
class AddRoles
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->attributes->get('cas_user') ?: $request->session()->get('cas_user');

        // Your own rule. Here: a column "is_admin" of your users table.
        $user['roles'] = optional($request->user())->is_admin ? ['admin'] : [];
        $request->attributes->set('cas_user', $user);

        return $next($request);
    }
}
```

```php
// Single role
Route::middleware(['cas.auth', AddRoles::class, 'cas.role:admin'])->group(function () {
    Route::get('/admin', [AdminController::class, 'index']);
});

// Multiple roles (user needs ANY of these roles)
Route::middleware(['cas.auth', AddRoles::class, 'cas.role:admin,manager,supervisor'])->group(function () {
    Route::get('/management', [ManagementController::class, 'index']);
});
```

## API Reference

### CasAuthService Methods

```php
// Build the SSO login URL -> {CAS_SERVER_URL}/sso/login?client_id=...
// One System ignores the optional parameter $returnUrl and always uses the
// registered callback. To come back to a page, use /cas/login?return_url=/reports.
$loginUrl = CasClient::getLoginUrl();

// Validate a single-use token SERVER-TO-SERVER.
// POST {CAS_SERVER_URL}/api/sso/validate  { token, client_id, client_secret }
// Returns the user array { id, username, email } if the server says "valid": true
// and names a user, else null. Always asks the server. Do not store the token.
$user = CasClient::validateToken($token);

// The user of a token that validateToken() has accepted, without asking the
// server. Always null unless CAS_CACHE_ENABLED is on. Do not use it for sign-in.
$user = CasClient::getUserFromToken($token);

// Service-to-service token issuance for a known user.
// POST {CAS_SERVER_URL}/api/sso/token  { client_id, client_secret, username }
$result = CasClient::generateSSOToken('jane.doe'); // ['token' => ..., 'redirect_url' => ...]

// Tell One System about a logout -> POST {CAS_SERVER_URL}/api/logout. This does
// not end the visitor's session there, see "Sign-Out". If you pass a token, its
// user is removed from the cache. The token is not sent.
$success = CasClient::logout($token);

// Role checking helpers. They read $user['roles'], which One System does not send.
$hasRole = CasClient::userHasRole($user, 'admin');
$hasAnyRole = CasClient::userHasAnyRole($user, ['admin', 'manager']);
$hasAllRoles = CasClient::userHasAllRoles($user, ['user', 'verified']);
```

### User Data Structure

```php
$user = [
    'id' => 1,
    'username' => 'john_doe',
    'email' => 'john@example.com',
];
```

One System does not send roles. The `cas.role` middleware and the role helpers read a `roles` field that your application has to add, see [CasRole Middleware](#casrole-middleware).

### Linked Accounts

People can connect their One System account with an account they already have in your application. One System then sends the name of that account in both `username` and `email`, together with `is_linked: true`. So `email` is not always an address.

This matters if you look for accounts in your own code. Look for an existing account by name only if `is_linked` is `true`; otherwise recognise people by `id`, which never changes. The package itself looks for an address and refuses a user name in its place, unless `CAS_ALLOW_USERNAME_AS_EMAIL=true`.

## Credential Check

When a person links their local account in One System, One System asks your application whether the password is right:

```
POST /auth/validate
{"username": "...", "password": "...", "validation_only": true}
```

- Right: `200 {"valid":true,"authenticated":true,"message":"Credentials validated successfully"}`
- Anything else: `401 {"valid":false,"authenticated":false,"message":"Invalid credentials"}`, whatever the reason
- Too many failures: the same reply with status 429 and a `Retry-After` header

Nobody is signed in by this, and the reply holds no user data. The accounts are the same as at sign-in. A user name that contains `@` is looked up in the `email` column. Any other must match exactly one account by `name` or `email`.

Every failure takes the same time, about as long as hashing six passwords, so the time does not tell who has an account. A right password is confirmed at once.

After 5 wrong passwords for one user name, or 50 in total, an IP address has to wait until 15 minutes after the first of them. An account allows 5 wrong passwords from one address, whichever name was used, and 20 from all addresses. After that even the right password is refused for the rest of the 15 minutes. This reply has status 401, because a 429 would tell that there is such an account.

The limits are in `config/cas-client.php`. Three things to know:

- All requests of One System come from one address, so do not set the limit per address too low.
- IPv6 addresses count by their first 64 bits, because one connection usually has all addresses that begin with them.
- Behind a proxy or load balancer, configure Laravel's [trusted proxies](https://laravel.com/docs/requests#configuring-trusted-proxies). Otherwise all visitors share one address.

The failures are counted in your cache. While the cache is down, no password is confirmed.

If your users do not link accounts, switch the check off with `CAS_CREDENTIAL_CHECK_ENABLED=false`.

## What This SDK Stores

| Where | What | How long | How to turn it off |
| --- | --- | --- | --- |
| Session | `cas_user`: what One System sent about the user (id, user name, e-mail address, and `is_linked` for a linked account). `authenticated`: `true`. `cas_local_login`: the id of the local account and the name of the guard. After a sign-in to a local account, also what `Auth::login()` stores. A message for the next page. With the cache on, the SHA-256 of a bearer token. | Until sign-out or until the session expires | Not possible. This is what keeps the visitor signed in. |
| Session | `url.intended`: the page that a visitor asked for before the sign-in | Until the sign-in or until the session expires | Not possible |
| `users` table | One row per person who signs in and has no account: `name` (the user name in One System), `email`, `password` (the hash of a random password that nobody knows) and Laravel's timestamps | Until you delete it | `CAS_CREATE_LOCAL_USERS=false`: only people with an account can sign in. `CAS_LOCAL_LOGIN=false`: the table is not used. |
| Cache | Failed credential checks: counters under a hash of user name and IP address, of the IP address, of account id and IP address, and of the account id. The `file` cache also gets an empty file `cas_credentials.lock`, which stays. | 15 minutes (`credential_check.decay_seconds`) | `CAS_CREDENTIAL_CHECK_ENABLED=false` |
| Cache | Nothing else by default. With `CAS_CACHE_ENABLED=true`: `cas_user` under the SHA-256 of the token, and a list of these hashes | `CAS_CACHE_TTL` seconds. Expired entries are removed when the next token is stored. At most `cache.max_entries`. Signing out removes the entry. | Off by default |
| Log | Failures: a message with a status code or the class and code of an error | As long as you keep your logs | `CAS_LOGGING_ENABLED=false` |
| Browser | Nothing but Laravel's own cookies | | |

The SSO token itself is never stored or logged by the package. It is part of the callback URL, though, so your web server's access log and the browser's history may contain it. There it is worthless as soon as your callback has used it, because One System accepts a token only once.

The package creates no tables or columns. The only files are the lock file above and what `cas:install` writes: `config/cas-client.php` and new keys in `.env`.

### Request Signatures

One System checks no request signature. Your client secret is what proves who you are. If you set `CAS_SIGNATURE_SECRET`, requests to One System still carry an HMAC SHA-256 signature in the header `X-Signature`, which One System ignores.

The `SignatureClient` class is deprecated. It never worked with One System, and all of its methods now throw a `RuntimeException`.

### Error Handling

`validateToken()` does not throw. It returns `null` if the token is refused, if the reply is not what it should be, or if One System cannot be reached. The log has the status code or the class of the error. After a redirect it also has the scheme and host that One System named.

## Troubleshooting

### Common Issues

1. **Authentication Loop**
   - Check that `CAS_CALLBACK_URL` is the callback registered in One System. If the token arrives at another page, the log says "Ignored a token in the URL"
   - Verify session configuration
   - Ensure middleware order is correct

2. **Token Validation Fails**
   - Verify client credentials in CAS server
   - Ensure CAS server is accessible
   - Look for "The CAS server" in the log: status 401 means that the token or your client credentials were refused, and 301, 302 or 308 that `CAS_SERVER_URL` is not the final address

3. **Role Access Denied**
   - One System does not send roles. Your application has to add them, see [CasRole Middleware](#casrole-middleware)
   - Check that your middleware runs after `cas.auth` and before `cas.role`

4. **"You could not be signed in because of a problem on this site"**
   - One System confirmed the user, but the sign-in to the local account failed. Look for "Sign-in refused" in the log.
   - Common reasons: a required column of your `users` table has no default value, or there is no `users` table. In that case set `CAS_LOCAL_LOGIN=false`.
   - If the log names `CAS_USER_MODEL`, that model does not read the accounts of your default guard. Write `CAS_USER_MODEL=` with nothing after it in `.env`.

5. **"Your account on this site cannot be used"**
   - The account exists, but your application does not let it in. Your user provider does not return it, or a listener for the `Login` event signs it out.

### Testing

Test your configuration:

```bash
# Test One System (CAS) server connectivity
curl -I http://127.0.0.1:8001/health

# Test token validation
php artisan tinker
>>> app(\CasSystem\LaravelClient\Services\CasAuthService::class)->validateToken('your-test-token');
```

## Upgrading

### From 1.0.5 or older

People get the accounts they had, and your published `config/cas-client.php` keeps working. The new `CAS_*` variables work with it. No migration has to run, and your database stays as it is.

#### What You Have to Do

Go through this list before you update. Most applications need only the last step.

| If your application… | …then |
| --- | --- |
| has no `users` table, or signs people in without a local account | set `CAS_LOCAL_LOGIN=false`. Otherwise nobody can sign in. |
| signs people in to other accounts than those of `App\Models\User` | write `CAS_USER_MODEL=` with nothing after it in `.env` |
| reads `session('cas_token')` | remove that. The token is no longer stored, and it cannot be used a second time anyway. `CasClient::logout()` works without it. |
| has API clients that send the same `Authorization: Bearer` token with several requests | set `CAS_CACHE_ENABLED=true`, **and** add `'max_entries' => 1000` to `cache` in your published `config/cas-client.php`. Without that line the cache stays off, because older files say `enabled` although nobody chose that. |
| sends `?token=` to other pages than the callback | set `CAS_CALLBACK_URL` to the callback that is registered in One System |
| has a `CAS_SERVER_URL` that redirects, for example from `http://` to `https://` | set the final address. Redirects are not followed. |
| shows the `$errors` of a failed sign-in | change the page of the package instead: `php artisan vendor:publish --tag=cas-client-views` |
| reads the columns `cas_user`, `cas_username`, `cas_token` or `cas_token_expires_at` of the `users` table | add them with a migration of your own, or new databases (also those of your tests) will not have them. New accounts no longer get `cas_user = 1`. |
| calls `SignatureClient`, or uses `firebase/php-jwt` without requiring it | see the [table below](#what-changed) |
| has published the middleware or the routes of the package | compare your copies with the new files |

Then update. `composer update` alone stays on version 1, so ask for version 2:

```bash
composer require insol-dev/central-authentication-server:^2.0
php artisan config:clear
php artisan route:clear
```

If your deployment runs `config:cache` and `route:cache`, run them again now.

If your cache store is `file` or `database`, also run `php artisan cache:clear` once, which empties the whole cache of your application. Older versions cached every user who signed in, and these stores can keep expired entries.

To be able to switch off new accounts in `.env`, change the line `'create_local_users' => true` in your published config file to `'create_local_users' => env('CAS_CREATE_LOCAL_USERS', true)`. Older versions ignored that variable, although `cas:install` wrote it.

#### What Changed

| What changed | To get the old behaviour back |
| --- | --- |
| Sign-in fails if the local login fails. It used to carry on without a local user, for example in applications without a `users` table. The same holds for bearer tokens: they are refused if the local accounts cannot be read. | `CAS_LOCAL_LOGIN=false`: people get in without a local user |
| `CAS_USER_MODEL` (default `App\Models\User`) must read the same accounts as the model of your default guard. With any other model nobody can sign in. | None. Write `CAS_USER_MODEL=` with nothing after it to use the model of that guard. |
| If your User model implements `MustVerifyEmail`, an account whose address was never confirmed gets a new random password at each sign-in through One System. See [Accounts With an Unconfirmed Address](#accounts-with-an-unconfirmed-address). | None. Confirm the address, and the password stays. |
| People whose account is marked as deleted (`SoftDeletes`) cannot sign in. With `CAS_CREATE_LOCAL_USERS=true` they used to get in without an account, or with a new one if your table allows a second row with the same address. | None. Restore the account, or create a new one. |
| The package has no migration any more, and it does not write `cas_user = 1` to new accounts. See [Columns Added by Older Versions](#columns-added-by-older-versions). | Your own migration |
| `cas_user` leaves the session when the local account is no longer signed in. | `CAS_LOCAL_LOGIN=false`: there is no local login that could end |
| A reply of One System without an e-mail address, or with a user name in its place, no longer matches or creates an account. It could match an account of somebody else. Accounts that an older version stored for a user name keep working. | `CAS_ALLOW_USERNAME_AS_EMAIL=true` accepts all user names. An empty address never matches. |
| E-mail addresses are compared without regard to capitals, but accents count, also in MySQL. | None |
| `?token=` is only accepted by `/cas/callback` and on the page that `CAS_CALLBACK_URL` names. | `CAS_ACCEPT_TOKEN_ON_ANY_URL=true` |
| The `cas.auth` middleware looks for the local account of everybody who comes with a token. It refuses the token if the account is closed or marked as deleted, or if there is none and the person would not get one at the sign-in. | `CAS_LOCAL_LOGIN=false`, if you do not use local accounts |
| The user cache is off, so a bearer token works once. | `CAS_CACHE_ENABLED=true`, and `max_entries` in your config file (see above) |
| `session('cas_token')` is gone. | None. You do not need it: the token cannot be used again, and `CasClient::logout()` works without it. |
| `POST /auth/validate` never signs anybody in, returns no user data, gives the same reply after the same time for every failure, slows down guessing, and accepts a `name` only if one account has it. | None. One System does not need any of it. The limits can be changed in the config file. |
| `POST /cas/auth/validate` is gone. Laravel's CSRF check refused it, unless you had made an exception. | None. One System uses `/auth/validate`. |
| Requests are not signed with the old default secret `default-signature-secret`. | Set `CAS_SIGNATURE_SECRET` |
| `SignatureClient` throws. | None. It never worked. Use `CasClient::validateToken()`. |
| After a failed sign-in, the visitor sees a page with the reason. There is no redirect with `$errors` any more, because it could go on for ever. Clients that ask for JSON get `{"success":false,"message":"..."}`. The status is 401, 403 or 500. | `php artisan vendor:publish --tag=cas-client-views`, then change the page |
| After the sign-in, people come to the page that `cas.auth` protected or that `/cas/login?return_url=` named, instead of `CAS_USER_DASHBOARD`. `return_url` only accepts pages of your own site. | None |
| Redirects of One System are not followed. | Set `CAS_SERVER_URL` to the final address |
| `CAS_TIMEOUT=0` means 30 seconds. It meant no limit. | A high number |
| `POST /cas/logout` also ends a login that is remembered in a cookie, and works while One System is down. | None |
| `cas:install` asks before it overwrites your config file or adds keys to `.env`. With `--no-interaction` it keeps the file and adds the keys. It no longer changes your User model. | `php artisan vendor:publish --tag=cas-client-config --force` overwrites the file |
| The log contains failures only, without tokens, user data and stack traces. | None |
| `firebase/php-jwt` is no longer installed. This package never used it, and Composer 2.9 and newer refuse its 6.x versions because of a security advisory. | If your own code uses it: `composer require firebase/php-jwt` |

### Columns Added by Older Versions

Every version up to 1.0.5 added four columns to your `users` table when you ran `php artisan migrate`: `cas_user`, `cas_username`, `cas_token` and `cas_token_expires_at`. The package no longer needs them, and new installations do not get them. It does not remove them from your database, because something of yours may use them. You can leave them where they are: nothing depends on it.

The package itself only ever wrote one of them: `cas_user` is `1` for accounts that the package created. The other three were always left empty.

1. **Update the package first.** Older versions write to `cas_user` and cannot create accounts without it.

2. **Check whether the columns exist and hold anything:**

   ```sql
   SELECT COUNT(*) FROM users WHERE cas_user = 1;
   SELECT COUNT(*) FROM users
   WHERE cas_username IS NOT NULL OR cas_token IS NOT NULL OR cas_token_expires_at IS NOT NULL;
   ```

   An "unknown column" error means that there is nothing to do. If the second number is not 0, your own code has written there. If you want to know later which accounts the package created, save the ids of the first query.

3. **Check whether your code uses them:**

   ```bash
   grep -rnE "cas_(user|username|token|token_expires_at)|CasUserTrait" app config database resources routes tests
   ```

   `session('cas_user')` is the session, not the column. The installer of older versions added `CasUserTrait` to your User model. All it does is make these columns fillable, so remove both lines with that name when you drop the columns. Think of reports, views in the database and other applications that read the table as well.

4. **Back up the table, then drop the columns** with a migration of your own (`php artisan make:migration drop_cas_columns_from_users_table`):

   ```php
   public function up()
   {
       // New databases never had these columns.
       $columns = array_filter(
           ['cas_user', 'cas_username', 'cas_token', 'cas_token_expires_at'],
           function ($column) {
               return Schema::hasColumn('users', $column);
           }
       );

       if ($columns) {
           Schema::table('users', function (Blueprint $table) use ($columns) {
               $table->dropColumn(array_values($columns));
           });
       }
   }
   ```

## Development

```bash
composer install
composer test
```

The tests start a small stand-in for One System on a free port of `127.0.0.1`. They are not part of the published package.

## License

This package is open-sourced software licensed under the [MIT license](LICENSE).

## Support

For support, visit [innovativesolution.com.np](https://innovativesolution.com.np/) or [create an issue](https://github.com/insol-dev/central-authentication-server/issues) on GitHub.
