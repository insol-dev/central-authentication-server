<?php

namespace CasSystem\LaravelClient\Support;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The accounts of this application, and which of them belongs to a user of
 * One System.
 *
 * @internal
 */
class LocalAccounts
{
    private $onlyDeleted = false;

    /**
     * Does this person get an account at the sign-in, if none is found? Not
     * without an e-mail address: there may be one that nobody can find.
     */
    public function isCreatedFor(array $casUser): bool
    {
        return config('cas-client.user.create_local_users', false) && $this->emailOf($casUser) !== null;
    }

    /**
     * The account of a person, even if it is only marked as deleted. Its model
     * does not show such an account, and without this the person would get a
     * second one. signIn() and isOpen() refuse it.
     */
    public function find(array $casUser)
    {
        $account = $this->search($casUser);

        if ($account || ! in_array(SoftDeletes::class, class_uses_recursive($this->model()))) {
            return $account;
        }

        $deleted = clone $this;
        $deleted->onlyDeleted = true;

        return $deleted->search($casUser);
    }

    private function search(array $casUser)
    {
        $email = $this->emailOf($casUser);

        if ($email === null) {
            return $this->findStoredUnderUserName($casUser['email'] ?? null);
        }

        // Not every database ignores capitals by itself. The second query
        // cannot use an index, so it only runs when the first finds nothing.
        return $this->findByEmail($email)
            ?: $this->withSameEmail($email, $this->query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->get());
    }

    /**
     * Versions up to 1.0.5 stored people who were linked by user name with that
     * name as "email". They keep their account. Only the same spelling counts,
     * because somebody else may have a similar name.
     */
    private function findStoredUnderUserName($userName)
    {
        if (! is_string($userName) || trim($userName) === '') {
            return null;
        }

        return $this->query()->where('email', $userName)->get()->first(function ($account) use ($userName) {
            return $account->email === $userName;
        });
    }

    public function findByEmail(string $email)
    {
        return $this->withSameEmail($email, $this->query()->where('email', $email)->get());
    }

    /**
     * Store an account for a user of One System, unless that is switched off or
     * One System sent no e-mail address.
     */
    public function create(array $casUser)
    {
        if (! $this->isCreatedFor($casUser)) {
            return null;
        }

        $email = $this->emailOf($casUser);
        $model = $this->model();
        $account = new $model();
        $account->name = $casUser['name'] ?? $casUser['username'] ?? $email;
        $account->email = $email;
        // Nobody knows this password: the person signs in through One System.
        $account->password = Hash::make(Str::random(40));
        $account->save();

        return $account;
    }

    /**
     * Sign somebody in to this account.
     *
     * @return array|null The login for SessionUser, or null if the application
     *                    does not let this account in
     */
    public function signIn($account): ?array
    {
        $seen = $this->seenByGuard($account);

        if (! $seen) {
            return null;
        }

        if ($seen instanceof MustVerifyEmail && ! $seen->hasVerifiedEmail() && ! $account->wasRecentlyCreated) {
            $this->lockOutWhoeverCreated($account);
        }

        $guard = Auth::guard();
        $login = ['guard' => Auth::getDefaultDriver(), 'id' => $account->getAuthIdentifier()];
        Auth::login($account);

        // Applications often close an account with a listener that signs it out.
        if (method_exists($guard, 'getName') && ! session()->has($guard->getName())) {
            EventLog::warning('The application ended the login of a user of One System at once');

            return null;
        }

        return $login;
    }

    /**
     * Does the application let this account in?
     */
    public function isOpen($account): bool
    {
        return $this->seenByGuard($account) !== null;
    }

    public function withId($id)
    {
        $provider = $this->provider();

        return $provider ? $provider->retrieveById($id) : $this->query()->find($id);
    }

    /**
     * Auth::login() passes on nothing but an id. This is what the default guard
     * finds under that id, or null if it is not the same person.
     */
    private function seenByGuard($account)
    {
        $seen = $this->withId($account->getAuthIdentifier());

        if ($seen && isset($seen->email) && strtolower($seen->email) === strtolower($account->email)) {
            return $seen;
        }

        EventLog::warning(
            'The default guard does not find the account of a user of One System. Either the application has closed it,'
            . ' or CAS_USER_MODEL does not read the accounts of that guard.',
            ['model' => get_class($account), 'guard' => Auth::getDefaultDriver()]
        );

        return null;
    }

    /**
     * Everybody can register with the address of somebody else. As long as
     * nobody has confirmed it, only the sign-in through One System shows whose
     * account this is.
     */
    private function lockOutWhoeverCreated($account)
    {
        $account->password = Hash::make(Str::random(40));

        // Not every table has a column for it.
        if (array_key_exists((string) $account->getRememberTokenName(), $account->getAttributes())) {
            $account->setRememberToken(Str::random(60));
        }

        $account->save();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $account->getAuthIdentifier())->delete();
        }
    }

    /**
     * Tell a person why they cannot sign in.
     */
    public function whyNot(array $casUser, $account = null): string
    {
        if ($account) {
            return 'Your account on this site cannot be used.';
        }

        return $this->emailOf($casUser) === null
            ? 'One System sent no e-mail address for you, so your account on this site cannot be found.'
                . ' If you linked this site by user name, link it by e-mail address instead.'
            : 'There is no account on this site for your e-mail address.';
    }

    public function query()
    {
        $model = $this->model();

        return $this->onlyDeleted ? $model::onlyTrashed() : $model::query();
    }

    /**
     * One System sends the user name in the e-mail field for accounts that were
     * linked by user name. That does not identify anybody here.
     */
    private function emailOf(array $casUser): ?string
    {
        $email = $casUser['email'] ?? null;

        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        $isAddress = preg_match('/^[^\s@]+@[^\s@]+\z/', $email) === 1;

        return $isAddress || config('cas-client.allow_username_as_email', false) ? $email : null;
    }

    /**
     * Databases find too much: for MySQL "jané@example.com" is the same as
     * "jane@example.com". strtolower() only changes a-z, which is wanted here:
     * mb_strtolower() makes a "k" of the Kelvin sign.
     */
    private function withSameEmail(string $email, $accounts)
    {
        return $accounts->first(function ($account) use ($email) {
            return strtolower($account->email) === strtolower($email);
        });
    }

    private function model(): string
    {
        $provider = $this->provider();
        $ofGuard = $provider instanceof EloquentUserProvider ? $provider->getModel() : null;
        $model = config('cas-client.user.model');

        // Not every application has App\Models\User, or App\Models\Auth\User,
        // which was the default up to 1.0.3.
        if (! $model || ! class_exists($model)) {
            $model = $ofGuard ?: config('auth.providers.users.model', 'App\Models\User');
        }

        if ($model !== $ofGuard && config('cas-client.local_login', true) && ! $this->readsRowsOfGuard($model)) {
            EventLog::warning(
                'Nobody can sign in to a local account, because its model does not read the accounts of the default guard.'
                . ' Leave CAS_USER_MODEL empty ("CAS_USER_MODEL=") to use the model of that guard, or set it to a model with the same'
                . ' connection, table and key.',
                ['model' => $model, 'guard' => Auth::getDefaultDriver()]
            );

            throw new \LogicException('CAS_USER_MODEL does not fit the default guard');
        }

        return $model;
    }

    /**
     * True as well if the application has a provider of its own: only the
     * account that seenByGuard() gets from it can tell.
     */
    private function readsRowsOfGuard(string $model): bool
    {
        $provider = $this->provider();
        $config = config('auth.providers.' . config('auth.guards.' . Auth::getDefaultDriver() . '.provider'));

        if ($provider instanceof EloquentUserProvider) {
            $rows = $this->rowsOf($provider->getModel());
        } elseif (($config['driver'] ?? null) === 'database') {
            $rows = [DB::connection($config['connection'] ?? null)->getName(), $config['table'], 'id'];
        } else {
            return true;
        }

        return $rows === $this->rowsOf($model);
    }

    private function rowsOf(string $model): ?array
    {
        if (! is_subclass_of($model, Model::class) || ! is_subclass_of($model, Authenticatable::class)) {
            return null;
        }

        $model = new $model();

        return [$model->getConnection()->getName(), $model->getTable(), $model->getAuthIdentifierName()];
    }

    /**
     * Where the default guard gets its accounts from. A guard of the application
     * does not have to say so.
     */
    private function provider()
    {
        $guard = Auth::guard();

        return method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
    }
}
