<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use FwsDoctrineAuth\Entity\RememberMeToken;
use FwsDoctrineAuth\RememberMe\RememberMeStoreInterface;
use FwsDoctrineAuth\RememberMe\StoredToken;

final class DoctrineRememberMeStore implements RememberMeStoreInterface
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function save(
        string $selector,
        string $validatorHash,
        string $userId,
        string $credential,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->entityManager->persist(
            new RememberMeToken($selector, $validatorHash, $userId, $credential, $createdAt, $expiresAt)
        );
        $this->entityManager->flush();
    }

    public function find(string $selector, DateTimeImmutable $now): ?StoredToken
    {
        $row = $this->entityManager->createQueryBuilder()
            ->select('t.userId, t.validatorHash, t.credential')
            ->from(RememberMeToken::class, 't')
            ->where('t.selector = :selector AND t.expiresAt > :now')
            ->setParameter('selector', $selector)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getOneOrNullResult();

        return $row === null ? null : new StoredToken($row['userId'], $row['validatorHash'], $row['credential']);
    }

    public function delete(string $selector): bool
    {
        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(RememberMeToken::class, 't')
            ->where('t.selector = :selector')
            ->setParameter('selector', $selector)
            ->getQuery()
            ->execute();

        return $deleted === 1;
    }

    public function deleteForUser(string $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RememberMeToken::class, 't')
            ->where('t.userId = :user')
            ->setParameter('user', $userId)
            ->getQuery()
            ->execute();
    }

    public function purge(DateTimeImmutable $now): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(RememberMeToken::class, 't')
            ->where('t.expiresAt <= :now')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();
    }
}
