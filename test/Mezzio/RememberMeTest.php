<?php

declare(strict_types=1);

namespace FwsDoctrineAuthTest\Mezzio;

use FwsDoctrineAuth\Event\RememberMeUsed;
use FwsDoctrineAuth\Exception\DoctrineAuthException;
use FwsDoctrineAuth\Mezzio\RememberMe;
use FwsDoctrineAuth\Mezzio\RememberMeCookie;
use FwsDoctrineAuth\Mezzio\RememberMeMiddleware;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuthTest\Support\FakeClock;
use FwsDoctrineAuthTest\Support\FakeUser;
use FwsDoctrineAuthTest\Support\InMemoryRememberMeStore;
use FwsDoctrineAuthTest\Support\InMemoryUserProvider;
use FwsDoctrineAuthTest\Support\RecordingDispatcher;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Mezzio\Session\Session;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function array_key_first;
use function explode;
use function gmdate;
use function preg_match;

final class RememberMeTest extends TestCase
{
    private const LIFETIME = 2592000;

    private FakeUser $user;
    private InMemoryUserProvider $users;
    private InMemoryRememberMeStore $store;
    private FakeClock $clock;
    private RecordingDispatcher $events;
    private SessionLogin $sessionLogin;
    private RememberMe $rememberMe;

    protected function setUp(): void
    {
        $this->user         = new FakeUser('7', 'user@example.com', 'hash');
        $this->users        = new InMemoryUserProvider($this->user);
        $this->store        = new InMemoryRememberMeStore();
        $this->clock        = new FakeClock();
        $this->events       = new RecordingDispatcher();
        $this->sessionLogin = new SessionLogin($this->users, $this->clock, 1800, 43200);
        $this->rememberMe   = new RememberMe(
            $this->users,
            $this->sessionLogin,
            $this->store,
            new RememberMeCookie(),
            $this->clock,
            self::LIFETIME,
        );
    }

    /**
     * The cookie value a response sets, or '' if it clears the cookie.
     */
    private function cookieValue(ResponseInterface $response): ?string
    {
        $header = $response->getHeaderLine('Set-Cookie');
        if ($header === '') {
            return null;
        }

        return explode('=', explode(';', $header, 2)[0], 2)[1];
    }

    private function rememberedCookie(): string
    {
        return $this->cookieValue($this->rememberMe->remember(new Response(), $this->user));
    }

    private function request(?string $cookie, ?SessionInterface $session = null): ServerRequest
    {
        return (new ServerRequest())
            ->withCookieParams($cookie === null ? [] : ['fws_remember_me' => $cookie])
            ->withAttribute(SessionMiddleware::SESSION_ATTRIBUTE, $session ?? new Session([]));
    }

    private function middleware(): RememberMeMiddleware
    {
        return new RememberMeMiddleware($this->rememberMe, $this->sessionLogin, $this->users, $this->events);
    }

    /**
     * Runs the middleware, and returns the response with the request the handler saw.
     *
     * @return array{ResponseInterface, ServerRequestInterface}
     */
    private function process(ServerRequest $request): array
    {
        $handler = new class implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new Response();
            }
        };

        $response = $this->middleware()->process($request, $handler);

        return [$response, $handler->request];
    }

    private function sessionOf(ServerRequestInterface $request): SessionInterface
    {
        return $request->getAttribute(SessionMiddleware::SESSION_ATTRIBUTE);
    }

    public function testRememberSetsAProtectedCookieThatLastsTheLifetime(): void
    {
        $header = $this->rememberMe->remember(new Response(), $this->user)->getHeaderLine('Set-Cookie');

        self::assertMatchesRegularExpression('/^fws_remember_me=[0-9a-f]{24}\.[0-9a-f]{64}; /', $header);
        self::assertStringContainsString('; Max-Age=' . self::LIFETIME . ';', $header);
        $expires = gmdate('D, d M Y H:i:s \\G\\M\\T', $this->clock->now()->getTimestamp() + self::LIFETIME);
        self::assertStringContainsString('; Expires=' . $expires . ';', $header);
        self::assertStringContainsString('; Path=/; Secure; HttpOnly; SameSite=Lax', $header);
    }

    public function testOnlyAHashOfTheValidatorIsStored(): void
    {
        [$selector, $validator] = explode('.', $this->rememberedCookie());

        $token = $this->store->find($selector, $this->clock->now());

        self::assertSame('7', $token?->userId);
        self::assertNotSame($validator, $token->validatorHash);
    }

    public function testAGoodCookieLogsTheUserIn(): void
    {
        [$response, $request] = $this->process($this->request($this->rememberedCookie()));

        $session = $this->sessionOf($request);
        self::assertSame('7', $session->get(SessionLogin::SESSION_KEY));
        self::assertTrue($session->isRegenerated());
        self::assertTrue($this->sessionLogin->isLoggedIn($session));
        self::assertSame([RememberMeUsed::class], $this->events->classes());
        self::assertSame($this->user, $this->events->events[0]->user);
        self::assertNotNull($this->cookieValue($response));
    }

    public function testEachUseReplacesTheToken(): void
    {
        $old = $this->rememberedCookie();

        [$response] = $this->process($this->request($old));
        $new        = $this->cookieValue($response);

        self::assertNotSame($old, $new);
        self::assertCount(1, $this->store->tokens);
        self::assertSame(explode('.', $new)[0], array_key_first($this->store->tokens));
    }

    public function testACopiedCookieStopsWorkingOnceEitherCopyIsUsed(): void
    {
        $cookie = $this->rememberedCookie();
        $this->process($this->request($cookie));

        [$response, $request] = $this->process($this->request($cookie));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertNull($this->cookieValue($response));
    }

    public function testUsingTheCookieRestartsItsLifetime(): void
    {
        $cookie = $this->rememberedCookie();
        $this->clock->advance(self::LIFETIME - 60);

        [$response] = $this->process($this->request($cookie));
        $this->clock->advance(self::LIFETIME - 60);

        [, $request] = $this->process($this->request($this->cookieValue($response)));
        self::assertTrue($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
    }

    public function testAnExpiredCookieDoesNotLogIn(): void
    {
        $cookie = $this->rememberedCookie();
        $this->clock->advance(self::LIFETIME);

        [, $request] = $this->process($this->request($cookie));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
    }

    public function testAWrongValidatorIsRejectedAndEndsTheToken(): void
    {
        [$selector] = explode('.', $this->rememberedCookie());

        [$response, $request] = $this->process($this->request($selector . '.' . str_repeat('0', 64)));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertSame('', $this->cookieValue($response));
        self::assertStringContainsString('Max-Age=0', $response->getHeaderLine('Set-Cookie'));
        self::assertSame([], $this->store->tokens);
    }

    public function testAMalformedCookieIsCleared(): void
    {
        [$response, $request] = $this->process($this->request('not-a-token'));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertSame('', $this->cookieValue($response));
    }

    /**
     * It may belong to a request that lost a race, whose winner has just set a replacement cookie.
     */
    public function testAnUnknownTokenLeavesTheCookieAlone(): void
    {
        [$response] = $this->process($this->request(str_repeat('a', 24) . '.' . str_repeat('b', 64)));

        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function testLosingARaceForTheTokenDoesNotLogInOrTouchTheCookie(): void
    {
        $cookie                    = $this->rememberedCookie();
        $this->store->loseNextRace = true;

        [$response, $request] = $this->process($this->request($cookie));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame([], $this->events->events);
    }

    public function testChangingThePasswordStopsTheCookieWorking(): void
    {
        $cookie           = $this->rememberedCookie();
        $this->user->hash = 'new-hash';

        [$response, $request] = $this->process($this->request($cookie));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertSame('', $this->cookieValue($response));
    }

    public function testDisablingTheAccountStopsTheCookieWorking(): void
    {
        $cookie              = $this->rememberedCookie();
        $this->user->enabled = false;

        [, $request] = $this->process($this->request($cookie));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
    }

    public function testALoggedInSessionIsLeftAlone(): void
    {
        $session = $this->sessionLogin->login(new Session(['basket' => 'item']), $this->user);
        $session->set('basket', 'item');
        $cookie = $this->rememberedCookie();

        [$response, $request] = $this->process($this->request($cookie, $session));

        self::assertSame('item', $this->sessionOf($request)->get('basket'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertCount(1, $this->store->tokens);
    }

    public function testATimedOutSessionIsLoggedBackIn(): void
    {
        $session = $this->sessionLogin->login(new Session([]), $this->user);
        $cookie  = $this->rememberedCookie();
        $this->clock->advance(1801);

        [, $request] = $this->process($this->request($cookie, $session));

        self::assertTrue($this->sessionLogin->isLoggedIn($this->sessionOf($request)));
    }

    public function testNoCookieDoesNothing(): void
    {
        [$response, $request] = $this->process($this->request(null));

        self::assertFalse($this->sessionOf($request)->has(SessionLogin::SESSION_KEY));
        self::assertFalse($response->hasHeader('Set-Cookie'));
    }

    public function testForgetEndsTheTokenAndClearsTheCookie(): void
    {
        $cookie = $this->rememberedCookie();

        $response = $this->rememberMe->forget($this->request($cookie), new Response());

        self::assertSame('', $this->cookieValue($response));
        self::assertSame([], $this->store->tokens);
    }

    public function testForgetWithoutACookieStillClearsIt(): void
    {
        self::assertSame('', $this->cookieValue($this->rememberMe->forget($this->request(null), new Response())));
    }

    public function testForgetEverywhereEndsOnlyThatUsersTokens(): void
    {
        $other = new FakeUser('8', 'other@example.com', 'hash');
        $this->users->users[] = $other;
        $this->rememberedCookie();
        $this->rememberedCookie();
        $this->rememberMe->remember(new Response(), $other);

        $this->rememberMe->forgetEverywhere($this->user);

        self::assertCount(1, $this->store->tokens);
    }

    public function testRememberingPurgesExpiredTokens(): void
    {
        $this->rememberedCookie();
        $this->clock->advance(self::LIFETIME);

        $this->rememberedCookie();

        self::assertCount(1, $this->store->tokens);
    }

    public function testMissingSessionMiddlewareFailsClearly(): void
    {
        $this->expectException(DoctrineAuthException::class);
        $this->expectExceptionMessage('SessionMiddleware');

        $this->middleware()->process(new ServerRequest(), $this->createMock(RequestHandlerInterface::class));
    }

    public function testCookieSettingsAreUsed(): void
    {
        $cookie = new RememberMeCookie('remember', '/app', 'example.com', false, 'Strict');

        self::assertSame(
            'remember=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/app; Domain=example.com; HttpOnly; SameSite=Strict',
            $cookie->clear()
        );
    }

    public function testAnUnknownSameSiteIsRefused(): void
    {
        $this->expectException(DoctrineAuthException::class);

        new RememberMeCookie(sameSite: 'lax');
    }

    public function testSameSiteNoneNeedsSecure(): void
    {
        $this->expectException(DoctrineAuthException::class);

        new RememberMeCookie(secure: false, sameSite: 'None');
    }

    public function testACookieNameThatWouldBreakTheHeaderIsRefused(): void
    {
        $this->expectException(DoctrineAuthException::class);

        new RememberMeCookie('bad; name');
    }
}
