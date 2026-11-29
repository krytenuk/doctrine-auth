<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Mezzio;

use DateTimeImmutable;
use FwsDoctrineAuth\Exception\DoctrineAuthException;
use Psr\Http\Message\ServerRequestInterface;

use function gmdate;
use function implode;
use function in_array;
use function is_string;
use function max;
use function preg_match;

/**
 * Reads the remember me cookie and writes its Set-Cookie headers. It is always HttpOnly, as scripts never need it.
 */
final class RememberMeCookie
{
    public function __construct(
        public readonly string $name = 'fws_remember_me',
        private readonly string $path = '/',
        private readonly ?string $domain = null,
        private readonly bool $secure = true,
        private readonly string $sameSite = 'Lax',
    ) {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
            throw new DoctrineAuthException('The remember me cookie name can only have letters, digits, _ . and -');
        }
        if (! in_array($sameSite, ['Strict', 'Lax', 'None'], true)) {
            throw new DoctrineAuthException('The remember me cookie same_site must be Strict, Lax or None');
        }
        if ($sameSite === 'None' && ! $secure) {
            throw new DoctrineAuthException('Browsers refuse a SameSite=None cookie unless it is secure');
        }
    }

    public function read(ServerRequestInterface $request): ?string
    {
        $value = $request->getCookieParams()[$this->name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function set(string $value, DateTimeImmutable $expiresAt, DateTimeImmutable $now): string
    {
        return $this->header($value, $expiresAt->getTimestamp(), max(0, $expiresAt->getTimestamp() - $now->getTimestamp()));
    }

    public function clear(): string
    {
        return $this->header('', 0, 0);
    }

    private function header(string $value, int $expires, int $maxAge): string
    {
        $parts = [
            $this->name . '=' . $value,
            'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $expires),
            'Max-Age=' . $maxAge,
            'Path=' . $this->path,
        ];
        if ($this->domain !== null) {
            $parts[] = 'Domain=' . $this->domain;
        }
        if ($this->secure) {
            $parts[] = 'Secure';
        }
        $parts[] = 'HttpOnly';
        $parts[] = 'SameSite=' . $this->sameSite;

        return implode('; ', $parts);
    }
}
