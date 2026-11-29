<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

use FwsDoctrineAuth\RememberMe\RememberMeStoreInterface;
use FwsDoctrineAuth\User\UserProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function bin2hex;
use function hash;
use function hash_equals;
use function preg_match;
use function random_bytes;

/**
 * Keeps users logged in between visits, with a cookie holding a random token. RememberMeMiddleware logs them back in.
 *
 * The cookie is "selector.validator". The selector finds the token and only a hash of the validator is stored, so a
 * database leak gives nobody a working cookie. Each use replaces the token, so a copied cookie stops working once
 * either copy is used. Changing the password or disabling the account stops the user's tokens working.
 */
final class RememberMe
{
    private const COOKIE_PATTERN = '/^([0-9a-f]{24})\.([0-9a-f]{64})$/';

    /**
     * @param int $lifetime Seconds a token lasts since it was last used
     */
    public function __construct(
        private readonly UserProviderInterface $users,
        private readonly SessionLogin $sessionLogin,
        private readonly RememberMeStoreInterface $store,
        private readonly RememberMeCookie $cookie,
        private readonly ClockInterface $clock,
        private readonly int $lifetime,
    ) {
    }

    /**
     * Call this after a login when the user asked to be remembered, and add the cookie to the response.
     */
    public function remember(ResponseInterface $response, object $user): ResponseInterface
    {
        return $response->withAddedHeader('Set-Cookie', $this->issue($user));
    }

    /**
     * Call this at logout. It stops this browser's token working and removes the cookie.
     */
    public function forget(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $value = $this->cookie->read($request);
        if ($value !== null && preg_match(self::COOKIE_PATTERN, $value, $matches) === 1) {
            $this->store->delete($matches[1]);
        }

        return $response->withAddedHeader('Set-Cookie', $this->cookie->clear());
    }

    /**
     * Stops the user's tokens working on every device. Sessions that are already logged in carry on until they end.
     */
    public function forgetEverywhere(object $user): void
    {
        $this->store->deleteForUser($this->users->getId($user));
    }

    /**
     * Whether the request has a remember me cookie, good or not.
     */
    public function hasCookie(ServerRequestInterface $request): bool
    {
        return $this->cookie->read($request) !== null;
    }

    /**
     * Checks the request's cookie, and replaces its token if it is good. RememberMeMiddleware calls this.
     */
    public function recall(ServerRequestInterface $request): RecallResult
    {
        $value = $this->cookie->read($request);
        if ($value === null) {
            return RecallResult::nothing();
        }
        if (preg_match(self::COOKIE_PATTERN, $value, $matches) !== 1) {
            return RecallResult::rejected($this->cookie->clear());
        }
        [, $selector, $validator] = $matches;

        // An unknown selector is left alone rather than cleared. It may be a request that lost a race with another
        // using the same cookie, and clearing it then could remove the replacement cookie the winner set.
        $token = $this->store->find($selector, $this->clock->now());
        if ($token === null) {
            return RecallResult::nothing();
        }

        $user = $this->users->findById($token->userId);
        if (
            ! hash_equals($token->validatorHash, $this->hashValidator($validator))
            || $user === null
            || ! $this->users->isEnabled($user)
            || ! hash_equals($this->sessionLogin->credentialFingerprint($user), $token->credential)
        ) {
            $this->store->delete($selector);

            return RecallResult::rejected($this->cookie->clear());
        }

        if (! $this->store->delete($selector)) {
            return RecallResult::nothing();
        }

        return RecallResult::success($user, $this->issue($user));
    }

    /**
     * Saves a new token and returns the Set-Cookie header for it.
     */
    private function issue(object $user): string
    {
        $now = $this->clock->now();
        $this->store->purge($now);

        $selector  = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $expiresAt = $now->modify('+' . $this->lifetime . ' seconds');

        $this->store->save(
            $selector,
            $this->hashValidator($validator),
            $this->users->getId($user),
            $this->sessionLogin->credentialFingerprint($user),
            $now,
            $expiresAt,
        );

        return $this->cookie->set($selector . '.' . $validator, $expiresAt, $now);
    }

    private function hashValidator(string $validator): string
    {
        return hash('sha256', $validator);
    }
}
