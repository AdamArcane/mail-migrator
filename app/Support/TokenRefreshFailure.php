<?php

namespace App\Support;

final class TokenRefreshFailure extends \RuntimeException
{
    public function __construct(public readonly bool $permanent)
    {
        parent::__construct($permanent ? 'Google authorization requires fresh consent.' : 'Google token renewal is temporarily unavailable.');
    }
}
