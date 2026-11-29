<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

/**
 * Which timeout ended a login. See the SessionExpired event.
 */
enum SessionTimeout
{
    /** Too long without a request to a protected page */
    case Idle;

    /** Too long since the user logged in, however active they were */
    case Absolute;
}
