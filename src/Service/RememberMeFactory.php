<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Service;

use FwsDoctrineAuth\Clock\SystemClock;
use FwsDoctrineAuth\Mezzio\RememberMe;
use FwsDoctrineAuth\Mezzio\RememberMeCookie;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuth\RememberMe\RememberMeStoreInterface;
use FwsDoctrineAuth\User\UserProviderInterface;
use Psr\Container\ContainerInterface;

final class RememberMeFactory
{
    public function __invoke(ContainerInterface $container): RememberMe
    {
        $config = $container->get('config')['doctrine-auth']['remember_me'] ?? [];
        $cookie = $config['cookie'] ?? [];

        return new RememberMe(
            $container->get(UserProviderInterface::class),
            $container->get(SessionLogin::class),
            $container->get(RememberMeStoreInterface::class),
            new RememberMeCookie(
                (string) ($cookie['name'] ?? 'fws_remember_me'),
                (string) ($cookie['path'] ?? '/'),
                isset($cookie['domain']) ? (string) $cookie['domain'] : null,
                (bool) ($cookie['secure'] ?? true),
                (string) ($cookie['same_site'] ?? 'Lax'),
            ),
            $container->get(SystemClock::class),
            (int) ($config['lifetime'] ?? 2592000),
        );
    }
}
