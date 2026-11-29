<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

use FwsDoctrineAuth\Event\RememberMeUsed;
use FwsDoctrineAuth\Exception\DoctrineAuthException;
use FwsDoctrineAuth\User\UserProviderInterface;
use Mezzio\Session\SessionInterface;
use Mezzio\Session\SessionMiddleware;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Logs in a user whose session is not logged in, if they have a good remember me cookie. Pipe it after SessionMiddleware.
 */
final class RememberMeMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly RememberMe $rememberMe,
        private readonly SessionLogin $sessionLogin,
        private readonly UserProviderInterface $users,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(SessionMiddleware::SESSION_ATTRIBUTE);
        if (! $session instanceof SessionInterface) {
            throw new DoctrineAuthException('SessionMiddleware must run before RememberMeMiddleware');
        }

        if (! $this->rememberMe->hasCookie($request) || $this->sessionLogin->isLoggedIn($session)) {
            return $handler->handle($request);
        }

        $result = $this->rememberMe->recall($request);
        if ($result->user !== null) {
            $session = $this->sessionLogin->login($session, $result->user);
            $request = $request->withAttribute(SessionMiddleware::SESSION_ATTRIBUTE, $session);
            $this->events->dispatch(new RememberMeUsed($result->user, $this->users->getId($result->user)));
        }

        $response = $handler->handle($request);

        return $result->setCookie === null ? $response : $response->withAddedHeader('Set-Cookie', $result->setCookie);
    }
}
