<?php

declare(strict_types=1);

namespace FwsDoctrineAuthTest\Mezzio;

use FwsDoctrineAuth\Event\SessionExpired;
use FwsDoctrineAuth\Exception\DoctrineAuthException;
use FwsDoctrineAuth\Mezzio\NoRolesProvider;
use FwsDoctrineAuth\Mezzio\RolesProviderInterface;
use FwsDoctrineAuth\Mezzio\SessionAuthentication;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuth\Mezzio\SessionTimeout;
use FwsDoctrineAuthTest\Support\FakeClock;
use FwsDoctrineAuthTest\Support\FakeUser;
use FwsDoctrineAuthTest\Support\InMemoryUserProvider;
use FwsDoctrineAuthTest\Support\RecordingDispatcher;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Mezzio\Authentication\DefaultUser;
use Mezzio\Authentication\UserInterface;
use Mezzio\Session\LazySession;
use Mezzio\Session\Session;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionMiddleware;
use Mezzio\Session\SessionPersistenceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionTest extends TestCase
{
    private FakeUser $user;
    private InMemoryUserProvider $users;
    private FakeClock $clock;
    private RecordingDispatcher $events;

    protected function setUp(): void
    {
        $this->events = new RecordingDispatcher();
        $this->user  = new FakeUser('7', 'user@example.com', 'hash');
        $this->users = new InMemoryUserProvider($this->user);
        $this->clock = new FakeClock();
    }

    private function sessionLogin(int $idleTimeout = 1800, int $absoluteTimeout = 43200): SessionLogin
    {
        return new SessionLogin($this->users, $this->clock, $idleTimeout, $absoluteTimeout, $this->events);
    }

    private function authentication(
        ?string $loginPath = null,
        ?RolesProviderInterface $roles = null,
        ?SessionLogin $sessionLogin = null,
    ): SessionAuthentication {
        return new SessionAuthentication(
            $this->users,
            $sessionLogin ?? $this->sessionLogin(),
            $roles ?? new NoRolesProvider(),
            new ResponseFactory(),
            static fn (string $identity, array $roles, array $details): UserInterface
                => new DefaultUser($identity, $roles, $details),
            $loginPath
        );
    }

    /**
     * The session that SessionMiddleware gives to the application.
     */
    private function lazySession(array $data = []): LazySession
    {
        $persistence = new class ($data) implements SessionPersistenceInterface {
            public function __construct(private readonly array $data)
            {
            }

            public function initializeSessionFromRequest(ServerRequestInterface $request): SessionInterface
            {
                return new Session($this->data, 'original-id');
            }

            public function persistSession(SessionInterface $session, ResponseInterface $response): ResponseInterface
            {
                return $response;
            }
        };

        return new LazySession($persistence, new ServerRequest());
    }

    private function loggedInSession(): LazySession
    {
        $session = $this->lazySession();
        $this->sessionLogin()->login($session, $this->user);

        return $session;
    }

    private function request(SessionInterface $session): ServerRequest
    {
        return (new ServerRequest())->withAttribute(SessionMiddleware::SESSION_ATTRIBUTE, $session);
    }

    public function testLoginRegeneratesTheSessionAndDropsItsOldContents(): void
    {
        $session = $this->lazySession(['from-before-login' => 'value']);

        $returned = $this->sessionLogin()->login($session, $this->user);

        self::assertSame($session, $returned);
        self::assertTrue($session->isRegenerated());
        self::assertSame('7', $session->get(SessionLogin::SESSION_KEY));
        self::assertFalse($session->has('from-before-login'));
    }

    /**
     * Session::regenerate() returns a clone, unlike LazySession. Ignoring that would lose the new session.
     */
    public function testLoginWorksWhenRegenerateReturnsANewInstance(): void
    {
        $returned = $this->sessionLogin()->login(new Session(['old' => 'value']), $this->user);

        self::assertTrue($returned->isRegenerated());
        self::assertSame('7', $returned->get(SessionLogin::SESSION_KEY));
        self::assertFalse($returned->has('old'));
    }

    public function testLogoutRegeneratesTheSessionAndEmptiesIt(): void
    {
        $session = $this->lazySession([SessionLogin::SESSION_KEY => '7', 'other' => 'value']);

        $this->sessionLogin()->logout($session);

        self::assertTrue($session->isRegenerated());
        self::assertSame([], $session->toArray());
    }

    public function testRecognisesALoggedInSession(): void
    {
        $session = $this->lazySession();
        $this->sessionLogin()->login($session, $this->user);

        $user = $this->authentication()->authenticate($this->request($session));

        self::assertSame('user@example.com', $user?->getIdentity());
    }

    public function testRolesComeFromTheProvider(): void
    {
        $roles = new class implements RolesProviderInterface {
            public function getRoles(object $user): array
            {
                return ['admin'];
            }
        };

        $user = $this->authentication(roles: $roles)
            ->authenticate($this->request($this->loggedInSession()));

        self::assertSame(['admin'], [...$user->getRoles()]);
    }

    public function testAnEmptySessionIsNotLoggedIn(): void
    {
        self::assertNull($this->authentication()->authenticate($this->request($this->lazySession())));
    }

    public function testAUserWhoNoLongerExistsIsNotLoggedIn(): void
    {
        $session = $this->lazySession([SessionLogin::SESSION_KEY => '999']);

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testDisablingAUserEndsTheirSessionStraightAway(): void
    {
        $session = $this->loggedInSession();
        self::assertNotNull($this->authentication()->authenticate($this->request($session)));

        $this->user->enabled = false;

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testMissingSessionMiddlewareFailsClearly(): void
    {
        $this->expectException(DoctrineAuthException::class);
        $this->expectExceptionMessage('SessionMiddleware');

        $this->authentication()->authenticate(new ServerRequest());
    }

    public function testUnauthorizedRequestsGetA401WithoutALoginPath(): void
    {
        self::assertSame(401, $this->authentication()->unauthorizedResponse(new ServerRequest())->getStatusCode());
    }

    public function testUnauthorizedRequestsRedirectToTheLoginPath(): void
    {
        $response = $this->authentication('/login')->unauthorizedResponse(new ServerRequest());

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function testChangingThePasswordEndsTheSession(): void
    {
        $session = $this->loggedInSession();
        self::assertNotNull($this->authentication()->authenticate($this->request($session)));

        $this->user->hash = 'new-hash';

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testASessionWithoutAFingerprintIsNotLoggedIn(): void
    {
        $session = $this->loggedInSession();
        $session->unset(SessionLogin::CREDENTIAL_KEY);

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testTheSessionDoesNotHoldThePasswordHash(): void
    {
        self::assertNotContains('hash', $this->loggedInSession()->toArray());
    }

    public function testLoggingInAgainUpdatesTheSessionAfterAPasswordChange(): void
    {
        $session          = $this->loggedInSession();
        $this->user->hash = 'new-hash';

        $this->sessionLogin()->login($session, $this->user);

        self::assertNotNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testLoginRecordsWhenItHappened(): void
    {
        $session = $this->loggedInSession();
        $now     = $this->clock->now()->getTimestamp();

        self::assertSame($now, $session->get(SessionLogin::LOGGED_IN_AT_KEY));
        self::assertSame($now, $session->get(SessionLogin::LAST_SEEN_AT_KEY));
    }

    public function testTheLoginEndsAfterTheIdleTimeout(): void
    {
        $session = $this->loggedInSession();
        $session->set('basket', ['item']);

        $this->clock->advance(1801);

        self::assertNull($this->authentication()->authenticate($this->request($session)));
        self::assertFalse($session->has(SessionLogin::SESSION_KEY));
        self::assertFalse($session->has(SessionLogin::CREDENTIAL_KEY));
        self::assertSame(['item'], $session->get('basket'));
    }

    public function testTheLoginLastsUntilTheIdleTimeout(): void
    {
        $session = $this->loggedInSession();

        $this->clock->advance(1800);

        self::assertNotNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testEachRequestRestartsTheIdleTimeout(): void
    {
        $session        = $this->loggedInSession();
        $authentication = $this->authentication();

        for ($i = 0; $i < 3; $i++) {
            $this->clock->advance(1500);
            self::assertNotNull($authentication->authenticate($this->request($session)));
        }

        self::assertSame($this->clock->now()->getTimestamp(), $session->get(SessionLogin::LAST_SEEN_AT_KEY));
    }

    public function testTheLoginEndsAfterTheAbsoluteTimeoutHoweverActiveTheUserIs(): void
    {
        $session        = $this->loggedInSession();
        $authentication = $this->authentication();

        for ($elapsed = 1500; $elapsed <= 43200; $elapsed += 1500) {
            $this->clock->advance(1500);
            self::assertNotNull($authentication->authenticate($this->request($session)));
        }

        $this->clock->advance(1500);

        self::assertNull($authentication->authenticate($this->request($session)));
        self::assertFalse($session->has(SessionLogin::SESSION_KEY));
    }

    public function testATimedOutLoginStaysEndedWhenTheUserComesBack(): void
    {
        $session = $this->loggedInSession();
        $this->clock->advance(1801);
        $this->authentication()->authenticate($this->request($session));

        $this->clock->advance(1);

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testAFailedRequestDoesNotRestartTheIdleTimeout(): void
    {
        $session = $this->loggedInSession();
        $before  = $session->get(SessionLogin::LAST_SEEN_AT_KEY);

        $this->clock->advance(60);
        $this->user->enabled = false;
        $this->authentication()->authenticate($this->request($session));

        self::assertSame($before, $session->get(SessionLogin::LAST_SEEN_AT_KEY));
    }

    public function testZeroTurnsTheTimeoutsOff(): void
    {
        $sessionLogin = $this->sessionLogin(0, 0);
        $session      = $this->lazySession();
        $sessionLogin->login($session, $this->user);

        $this->clock->advance(86400 * 365);

        self::assertNotNull($this->authentication(sessionLogin: $sessionLogin)->authenticate($this->request($session)));
    }

    public function testASessionWithoutTimestampsIsNotLoggedIn(): void
    {
        $session = $this->loggedInSession();
        $session->unset(SessionLogin::LOGGED_IN_AT_KEY);

        self::assertNull($this->authentication()->authenticate($this->request($session)));
    }

    public function testAnIdleTimeoutDispatchesSessionExpired(): void
    {
        $session = $this->loggedInSession();
        $this->clock->advance(1801);

        $this->authentication()->authenticate($this->request($session));

        self::assertSame([SessionExpired::class], $this->events->classes());
        $event = $this->events->events[0];
        self::assertSame('7', $event->userId);
        self::assertSame(SessionTimeout::Idle, $event->timeout);
        self::assertSame($session, $event->session);
    }

    public function testAnAbsoluteTimeoutDispatchesSessionExpired(): void
    {
        $session = $this->loggedInSession();
        $session->set(SessionLogin::LOGGED_IN_AT_KEY, $this->clock->now()->getTimestamp() - 43201);

        $this->authentication()->authenticate($this->request($session));

        self::assertSame(SessionTimeout::Absolute, $this->events->events[0]->timeout);
    }

    public function testTheAbsoluteTimeoutWinsWhenBothHavePassed(): void
    {
        $session = $this->loggedInSession();
        $this->clock->advance(43201);

        $this->authentication()->authenticate($this->request($session));

        self::assertSame(SessionTimeout::Absolute, $this->events->events[0]->timeout);
    }

    /**
     * So a listener can leave a message in the session for the login page.
     */
    public function testListenersSeeTheSessionAfterTheLoginHasGone(): void
    {
        $session = $this->loggedInSession();
        $events  = new class implements \Psr\EventDispatcher\EventDispatcherInterface {
            public ?bool $loggedInDuringEvent = null;

            public function dispatch(object $event): object
            {
                $this->loggedInDuringEvent = $event->session->has(SessionLogin::SESSION_KEY);
                $event->session->set('logged_out_reason', 'inactivity');

                return $event;
            }
        };
        $sessionLogin = new SessionLogin($this->users, $this->clock, 1800, 43200, $events);
        $this->clock->advance(1801);

        $this->authentication(sessionLogin: $sessionLogin)->authenticate($this->request($session));

        self::assertFalse($events->loggedInDuringEvent);
        self::assertSame('inactivity', $session->get('logged_out_reason'));
    }

    public function testNoEventWhileTheLoginIsWithinItsTimeouts(): void
    {
        $session = $this->loggedInSession();
        $this->clock->advance(1800);

        $this->authentication()->authenticate($this->request($session));

        self::assertSame([], $this->events->events);
    }

    public function testNoEventForASessionWithoutTimestamps(): void
    {
        $session = $this->loggedInSession();
        $session->unset(SessionLogin::LAST_SEEN_AT_KEY);

        $this->authentication()->authenticate($this->request($session));

        self::assertSame([], $this->events->events);
    }

    public function testNoEventOnceTheTimedOutLoginHasEnded(): void
    {
        $session = $this->loggedInSession();
        $this->clock->advance(1801);
        $this->authentication()->authenticate($this->request($session));
        $this->authentication()->authenticate($this->request($session));

        self::assertCount(1, $this->events->events);
    }
}
