<?php

namespace App\Support;

final class TokenRefreshFailure extends \RuntimeException
{
    public function __construct(public readonly bool $permanent, string $provider = 'Google')
    {
        parent::__construct($provider === 'IMAP' ? 'Reconnect the IMAP mailbox to continue.' : ($permanent ? $provider.' authorization requires fresh consent.' : $provider.' token renewal is temporarily unavailable.'));
    }
}
