<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Event;

/**
 * A user was logged in by their remember me cookie, rather than with their password.
 */
final class RememberMeUsed
{
    public function __construct(
        public readonly object $user,
        public readonly string $userId,
    ) {
    }
}
