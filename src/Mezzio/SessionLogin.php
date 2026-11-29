<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

use FwsDoctrineAuth\Clock\SystemClock;
use FwsDoctrineAuth\Event\SessionExpired;
use FwsDoctrineAuth\User\UserProviderInterface;
use Mezzio\Session\SessionInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function hash;
use function hash_equals;
use function is_int;
use function is_string;

/**
 * Marks a session as logged in or logged out, and ends logins that have timed out.
 */
final class SessionLogin
{
    public const SESSION_KEY = 'fws_doctrine_auth.user_id';
    public const CREDENTIAL_KEY = 'fws_doctrine_auth.credential';
    public const LOGGED_IN_AT_KEY = 'fws_doctrine_auth.logged_in_at';
    public const LAST_SEEN_AT_KEY = 'fws_doctrine_auth.last_seen_at';

    /**
     * @param int $idleTimeout     Seconds a login lasts without a request, or 0 for no limit
     * @param int $absoluteTimeout Seconds a login lasts however active the user is, or 0 for no limit
     * @param EventDispatcherInterface|null $events Receives SessionExpired when a login times out
     */
    public function __construct(
        private readonly UserProviderInterface $users,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly int $idleTimeout = 0,
        private readonly int $absoluteTimeout = 0,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    /**
     * The session ID changes at login. Otherwise anyone who planted a known ID in the browser beforehand would share
     * the logged-in session.
     *
     * A fingerprint of the password hash is kept in the session too, so changing a password ends every other session.
     * After changing a password for a user who stays logged in, call this again to update their own session.
     *
     * @return SessionInterface The session to use from now on. SessionMiddleware's session updates itself, but other
     *                          implementations of regenerate() return a new instance
     */
    public function login(SessionInterface $session, object $user): SessionInterface
    {
        $session->clear();
        $session = $session->regenerate();
        $session->set(self::SESSION_KEY, $this->users->getId($user));
        $session->set(self::CREDENTIAL_KEY, $this->credentialFingerprint($user));

        $now = $this->clock->now()->getTimestamp();
        $session->set(self::LOGGED_IN_AT_KEY, $now);
        $session->set(self::LAST_SEEN_AT_KEY, $now);

        return $session;
    }

    /**
     * @return SessionInterface The session to use from now on. See login()
     */
    public function logout(SessionInterface $session): SessionInterface
    {
        $session->clear();

        return $session->regenerate();
    }

    /**
     * Whether the session holds a login within its timeouts. It does not load the user, so a disabled account or changed
     * password is only noticed by SessionAuthentication.
     */
    public function isLoggedIn(SessionInterface $session): bool
    {
        return is_string($session->get(self::SESSION_KEY)) && $this->isWithinTimeouts($session);
    }

    /**
     * Whether the login is within its idle and absolute timeouts. If it is not, the login ends, leaving the rest of the
     * session alone, and SessionExpired is dispatched. A session logged in without the timestamps counts as timed out,
     * without the event, as there is no telling how long it has been.
     */
    public function isWithinTimeouts(SessionInterface $session): bool
    {
        $loggedInAt = $session->get(self::LOGGED_IN_AT_KEY);
        $lastSeenAt = $session->get(self::LAST_SEEN_AT_KEY);
        if (! is_int($loggedInAt) || ! is_int($lastSeenAt)) {
            $this->end($session);

            return false;
        }

        $timeout = $this->timedOut($loggedInAt, $lastSeenAt);
        if ($timeout === null) {
            return true;
        }

        $userId = $session->get(self::SESSION_KEY);
        $this->end($session);
        if (is_string($userId)) {
            $this->events?->dispatch(new SessionExpired($userId, $timeout, $session));
        }

        return false;
    }

    /**
     * Records a request by the logged-in user, which restarts the idle timeout.
     */
    public function recordActivity(SessionInterface $session): void
    {
        $session->set(self::LAST_SEEN_AT_KEY, $this->clock->now()->getTimestamp());
    }

    /**
     * Whether a session's fingerprint still matches the user's password.
     */
    public function isCurrent(SessionInterface $session, object $user): bool
    {
        $fingerprint = $session->get(self::CREDENTIAL_KEY);

        return is_string($fingerprint) && hash_equals($this->credentialFingerprint($user), $fingerprint);
    }

    /**
     * A fingerprint of the user's password hash, which changes when the password does.
     */
    public function credentialFingerprint(object $user): string
    {
        return hash('sha256', (string) $this->users->getPasswordHash($user));
    }

    /**
     * The timeout that has passed, or null if neither has. The absolute one wins if both have.
     */
    private function timedOut(int $loggedInAt, int $lastSeenAt): ?SessionTimeout
    {
        $now = $this->clock->now()->getTimestamp();

        return match (true) {
            $this->absoluteTimeout > 0 && $now - $loggedInAt > $this->absoluteTimeout => SessionTimeout::Absolute,
            $this->idleTimeout > 0 && $now - $lastSeenAt > $this->idleTimeout          => SessionTimeout::Idle,
            default                                                                    => null,
        };
    }

    /**
     * Removes the login from the session, keeping anything else in it.
     */
    private function end(SessionInterface $session): void
    {
        $session->unset(self::SESSION_KEY);
        $session->unset(self::CREDENTIAL_KEY);
        $session->unset(self::LOGGED_IN_AT_KEY);
        $session->unset(self::LAST_SEEN_AT_KEY);
    }
}
