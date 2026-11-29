<?php

declare(strict_types=1);

namespace FwsDoctrineAuth;

use FwsDoctrineAuth\Clock\SystemClock;
use FwsDoctrineAuth\Doctrine\AttributeUserProvider;
use FwsDoctrineAuth\Doctrine\DoctrineLoginThrottle;
use FwsDoctrineAuth\Doctrine\DoctrinePasswordResetStore;
use FwsDoctrineAuth\Doctrine\DoctrineRememberMeStore;
use FwsDoctrineAuth\Doctrine\LoginLogListener;
use FwsDoctrineAuth\Event\AuthEventDispatcher;
use FwsDoctrineAuth\Event\LoginSucceeded;
use FwsDoctrineAuth\Login\LoginService;
use FwsDoctrineAuth\Mezzio\NoRolesProvider;
use FwsDoctrineAuth\Mezzio\RememberMe;
use FwsDoctrineAuth\Mezzio\RememberMeMiddleware;
use FwsDoctrineAuth\Mezzio\RolesProviderInterface;
use FwsDoctrineAuth\Mezzio\SessionAuthentication;
use FwsDoctrineAuth\Mezzio\SessionLogin;
use FwsDoctrineAuth\Mezzio\TwoFactorLogin;
use FwsDoctrineAuth\Password\NativePasswordHasher;
use FwsDoctrineAuth\Password\PasswordHasherInterface;
use FwsDoctrineAuth\PasswordReset\PasswordResetService;
use FwsDoctrineAuth\PasswordReset\PasswordResetStoreInterface;
use FwsDoctrineAuth\RememberMe\RememberMeStoreInterface;
use FwsDoctrineAuth\Throttle\LoginThrottleInterface;
use FwsDoctrineAuth\TwoFactor\EnabledMethodsPolicy;
use FwsDoctrineAuth\TwoFactor\NoTwoFactorPolicy;
use FwsDoctrineAuth\TwoFactor\TwoFactorMethods;
use FwsDoctrineAuth\TwoFactor\TwoFactorPolicyInterface;
use FwsDoctrineAuth\User\UserProviderInterface;
use Mezzio\Authentication\AuthenticationInterface;

/**
 * Every interface below is an alias, so an application can replace any part by pointing it at its own class.
 * The exception is PasswordReset\AuthMailerInterface, which has no default. The application has to provide it.
 */
final class ConfigProvider
{
    public function __invoke(): array
    {
        return [
            'dependencies'  => $this->getDependencies(),
            'doctrine'      => $this->getDoctrineConfig(),
            'doctrine-auth' => $this->getDefaults(),
        ];
    }

    public function getDependencies(): array
    {
        return [
            'aliases'    => [
                AuthenticationInterface::class     => SessionAuthentication::class,
                LoginThrottleInterface::class      => DoctrineLoginThrottle::class,
                PasswordHasherInterface::class     => NativePasswordHasher::class,
                PasswordResetStoreInterface::class => DoctrinePasswordResetStore::class,
                RememberMeStoreInterface::class    => DoctrineRememberMeStore::class,
                RolesProviderInterface::class      => NoRolesProvider::class,
                TwoFactorPolicyInterface::class    => EnabledMethodsPolicy::class,
                UserProviderInterface::class       => AttributeUserProvider::class,
            ],
            'invokables' => [
                NativePasswordHasher::class => NativePasswordHasher::class,
                NoRolesProvider::class      => NoRolesProvider::class,
                NoTwoFactorPolicy::class    => NoTwoFactorPolicy::class,
                SystemClock::class          => SystemClock::class,
            ],
            'factories'  => [
                AttributeUserProvider::class      => Service\AttributeUserProviderFactory::class,
                AuthEventDispatcher::class        => Service\AuthEventDispatcherFactory::class,
                DoctrineLoginThrottle::class      => Service\DoctrineLoginThrottleFactory::class,
                DoctrinePasswordResetStore::class => Service\DoctrinePasswordResetStoreFactory::class,
                DoctrineRememberMeStore::class    => Service\DoctrineRememberMeStoreFactory::class,
                EnabledMethodsPolicy::class       => Service\EnabledMethodsPolicyFactory::class,
                LoginLogListener::class           => Service\LoginLogListenerFactory::class,
                LoginService::class               => Service\LoginServiceFactory::class,
                PasswordResetService::class       => Service\PasswordResetServiceFactory::class,
                RememberMe::class                 => Service\RememberMeFactory::class,
                RememberMeMiddleware::class       => Service\RememberMeMiddlewareFactory::class,
                SessionAuthentication::class      => Service\SessionAuthenticationFactory::class,
                SessionLogin::class               => Service\SessionLoginFactory::class,
                TwoFactorLogin::class             => Service\TwoFactorLoginFactory::class,
                TwoFactorMethods::class           => Service\TwoFactorMethodsFactory::class,
            ],
        ];
    }

    /**
     * Adds the module's entities to the default entity manager's attribute driver.
     */
    public function getDoctrineConfig(): array
    {
        return [
            'driver' => [
                'orm_default' => [
                    'paths' => [__DIR__ . '/Entity'],
                ],
            ],
        ];
    }

    public function getDefaults(): array
    {
        return [
            'throttle'  => [
                'account' => [
                    'max_attempts' => 5,
                    'window'       => 900,
                ],
                'ip'      => [
                    'max_attempts' => 50,
                    'window'       => 900,
                    'block_for'    => 3600,
                ],
            ],
            'password_reset' => [
                'lifetime' => 3600,
                'window'   => 3600,
                'account'  => ['max_requests' => 3],
                'ip'       => ['max_requests' => 10],
            ],
            'session' => [
                'idle_timeout'     => 1800, // 30 minutes
                'absolute_timeout' => 43200, // 12 hours
            ],
            'remember_me' => [
                'lifetime' => 2592000, // 30 days
                'cookie'   => [
                    'name'      => 'fws_remember_me',
                    'path'      => '/',
                    'domain'    => null,
                    'secure'    => true,
                    'same_site' => 'Lax',
                ],
            ],
            'two_factor' => [
                'lifetime' => 300,
                'methods'  => [],
            ],
            'listeners' => [
                LoginSucceeded::class => [
                    'login-log' => LoginLogListener::class,
                ],
            ],
        ];
    }
}
