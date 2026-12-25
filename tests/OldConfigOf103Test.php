<?php

namespace CasSystem\LaravelClient\Tests;

/**
 * Versions up to 1.0.3 published another default model.
 */
class OldConfigOf103Test extends OldConfigTest
{
    protected $published = 'config-published-by-1.0.3.php';
    protected $defaultModel = 'App\Models\Auth\User';
}
