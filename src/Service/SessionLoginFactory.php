<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Service;

use FwsDoctrineAuth\Clock\SystemClock;
use FwsDoctrineAuth\Event\AuthEventDispatcher;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuth\User\UserProviderInterface;
use Psr\Container\ContainerInterface;

final class SessionLoginFactory
{
    public function __invoke(ContainerInterface $container): SessionLogin
    {
        $config = $container->get('config')['doctrine-auth']['session'] ?? [];

        return new SessionLogin(
            $container->get(UserProviderInterface::class),
            $container->get(SystemClock::class),
            (int) ($config['idle_timeout'] ?? 0),
            (int) ($config['absolute_timeout'] ?? 0),
            $container->get(AuthEventDispatcher::class),
        );
    }
}
