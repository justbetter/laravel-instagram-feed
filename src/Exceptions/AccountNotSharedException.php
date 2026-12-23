<?php

namespace JustBetter\InstagramFeed\Exceptions;

class AccountNotSharedException extends \Exception
{
    /**
     * @param  array<int, string>  $shared
     */
    public static function new(string $username, array $shared): self
    {
        return new self(sprintf(
            'The Instagram account "%s" was not shared during the login. Shared accounts: %s',
            $username, implode(', ', $shared) ?: 'none'
        ));
    }
}
