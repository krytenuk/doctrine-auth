<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Service;

use FwsDoctrineAuth\Event\AuthEventDispatcher;
use FwsDoctrineAuth\Mezzio\RememberMe;
use FwsDoctrineAuth\Mezzio\RememberMeMiddleware;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuth\User\UserProviderInterface;
use Psr\Container\ContainerInterface;

final class RememberMeMiddlewareFactory
{
    public function __invoke(ContainerInterface $container): RememberMeMiddleware
    {
        return new RememberMeMiddleware(
            $container->get(RememberMe::class),
            $container->get(SessionLogin::class),
            $container->get(UserProviderInterface::class),
            $container->get(AuthEventDispatcher::class),
        );
    }
}
