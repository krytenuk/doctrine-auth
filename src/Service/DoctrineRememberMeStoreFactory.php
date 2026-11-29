<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Service;

use FwsDoctrineAuth\Doctrine\DoctrineRememberMeStore;
use Psr\Container\ContainerInterface;

final class DoctrineRememberMeStoreFactory
{
    public function __invoke(ContainerInterface $container): DoctrineRememberMeStore
    {
        return new DoctrineRememberMeStore(EntityManagerLocator::get($container));
    }
}
