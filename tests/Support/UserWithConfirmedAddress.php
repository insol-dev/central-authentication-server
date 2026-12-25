<?php

namespace CasSystem\LaravelClient\Tests\Support;

use Illuminate\Contracts\Auth\MustVerifyEmail;

/**
 * An application that sends new people an e-mail to confirm their address.
 */
class UserWithConfirmedAddress extends User implements MustVerifyEmail
{
}
