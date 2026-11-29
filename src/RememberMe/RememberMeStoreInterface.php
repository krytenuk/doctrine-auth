<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\RememberMe;

use DateTimeImmutable;

/**
 * Remember me tokens. Each is found by its selector, and holds a hash of its validator, so a database leak gives nobody a
 * working cookie.
 */
interface RememberMeStoreInterface
{
    /**
     * @param string $credential A fingerprint of the user's password hash, so changing the password stops the token
     */
    public function save(
        string $selector,
        string $validatorHash,
        string $userId,
        string $credential,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $expiresAt,
    ): void;

    /**
     * The token with this selector, if it has not expired.
     */
    public function find(string $selector, DateTimeImmutable $now): ?StoredToken;

    /**
     * Remove a token. Only one caller gets true, however many are racing to remove it.
     */
    public function delete(string $selector): bool;

    /**
     * Remove all of a user's tokens, on every device.
     */
    public function deleteForUser(string $userId): void;

    /**
     * Remove expired tokens.
     */
    public function purge(DateTimeImmutable $now): void;
}
