<?php

declare(strict_types=1);

namespace FwsDoctrineAuth\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'remember_me_token')]
#[ORM\UniqueConstraint(name: 'remember_me_token_selector', columns: ['selector'])]
#[ORM\Index(name: 'remember_me_token_user', columns: ['user_id'])]
#[ORM\Index(name: 'remember_me_token_expires', columns: ['expires_at'])]
class RememberMeToken
{
    #[ORM\Id, ORM\Column(type: Types::INTEGER), ORM\GeneratedValue]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'selector', type: Types::STRING, length: 24)]
        private string $selector,
        #[ORM\Column(name: 'validator_hash', type: Types::STRING, length: 64)]
        private string $validatorHash,
        #[ORM\Column(name: 'user_id', type: Types::STRING, length: 64)]
        private string $userId,
        #[ORM\Column(name: 'credential', type: Types::STRING, length: 64)]
        private string $credential,
        #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $expiresAt,
    ) {
    }

    public function getSelector(): string
    {
        return $this->selector;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
