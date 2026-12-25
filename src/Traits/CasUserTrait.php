<?php

namespace CasSystem\LaravelClient\Traits;

/**
 * Makes the four cas_* columns fillable that version 1.0.5 and older added to
 * the users table.
 *
 * @deprecated The package neither creates nor reads nor writes these columns.
 */
trait CasUserTrait
{
    /**
     * Initialize the trait
     * 
     * @return void
     */
    public function initializeCasUserTrait()
    {
        $this->mergeFillable([
            'cas_user',
            'cas_username', 
            'cas_token', 
            'cas_token_expires_at'
        ]);
        
        $this->mergeCasts([
            'cas_user' => 'boolean',
            'cas_token_expires_at' => 'datetime',
        ]);
    }
}
