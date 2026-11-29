<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

/**
 * What RememberMe::recall() found. See RememberMeMiddleware.
 */
final class RecallResult
{
    /**
     * @param object|null $user      The user to log in, if the cookie was good
     * @param string|null $setCookie A Set-Cookie header to add to the response, or null to leave the cookie alone
     */
    private function __construct(
        public readonly ?object $user,
        public readonly ?string $setCookie,
    ) {
    }

    public static function success(object $user, string $setCookie): self
    {
        return new self($user, $setCookie);
    }

    public static function rejected(string $clearCookie): self
    {
        return new self(null, $clearCookie);
    }

    public static function nothing(): self
    {
        return new self(null, null);
    }
}
