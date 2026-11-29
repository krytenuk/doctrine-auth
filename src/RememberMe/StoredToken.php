<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\RememberMe;

final class StoredToken
{
    public function __construct(
        public readonly string $userId,
        public readonly string $validatorHash,
        public readonly string $credential,
    ) {
    }
}
