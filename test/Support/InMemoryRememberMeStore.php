<?php

declare(strict_types=1);

namespace FwsDoctrineAuthTest\Support;

use DateTimeImmutable;
use FwsDoctrineAuth\RememberMe\RememberMeStoreInterface;
use FwsDoctrineAuth\RememberMe\StoredToken;

use function array_filter;

final class InMemoryRememberMeStore implements RememberMeStoreInterface
{
    /** @var array<string, array{token: StoredToken, expiresAt: DateTimeImmutable}> */
    public array $tokens = [];

    /** Makes the next delete() report that another request got there first */
    public bool $loseNextRace = false;

    public function save(
        string $selector,
        string $validatorHash,
        string $userId,
        string $credential,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->tokens[$selector] = [
            'token'     => new StoredToken($userId, $validatorHash, $credential),
            'expiresAt' => $expiresAt,
        ];
    }

    public function find(string $selector, DateTimeImmutable $now): ?StoredToken
    {
        $row = $this->tokens[$selector] ?? null;

        return $row !== null && $row['expiresAt'] > $now ? $row['token'] : null;
    }

    public function delete(string $selector): bool
    {
        if ($this->loseNextRace) {
            $this->loseNextRace = false;
            unset($this->tokens[$selector]);

            return false;
        }

        $found = isset($this->tokens[$selector]);
        unset($this->tokens[$selector]);

        return $found;
    }

    public function deleteForUser(string $userId): void
    {
        $this->tokens = array_filter($this->tokens, static fn (array $row): bool => $row['token']->userId !== $userId);
    }

    public function purge(DateTimeImmutable $now): void
    {
        $this->tokens = array_filter($this->tokens, static fn (array $row): bool => $row['expiresAt'] > $now);
    }
}
