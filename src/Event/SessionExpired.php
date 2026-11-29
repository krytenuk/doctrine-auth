<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Event;

use FwsDoctrineAuth\Mezzio\SessionTimeout;
use Mezzio\Session\SessionInterface;

/**
 * A login timed out. The login has already gone from the session, so a listener can put something there for the login
 * page to read, such as a "you were logged out due to inactivity" message.
 *
 * The user is not loaded, so there is only their ID.
 */
final class SessionExpired
{
    public function __construct(
        public readonly string $userId,
        public readonly SessionTimeout $timeout,
        public readonly SessionInterface $session,
    ) {
    }
}
