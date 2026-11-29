<?php

declare(strict_types=1);

namespace FwsDoctrineAuthTest\Doctrine;

use FwsDoctrineAuth\Doctrine\DoctrineRememberMeStore;
use FwsDoctrineAuth\Entity\RememberMeToken;
use FwsDoctrineAuthTest\Support\DoctrineTestCase;
use FwsDoctrineAuthTest\Support\FakeClock;

final class DoctrineRememberMeStoreTest extends DoctrineTestCase
{
    private DoctrineRememberMeStore $store;
    private FakeClock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new DoctrineRememberMeStore($this->entityManager);
        $this->clock = new FakeClock();
    }

    private function save(string $selector = 'selector', string $user = '7', int $lifetime = 600): void
    {
        $now = $this->clock->now();
        $this->store->save($selector, 'validator-hash', $user, 'credential', $now, $now->modify('+' . $lifetime . ' seconds'));
    }

    public function testFindsAToken(): void
    {
        $this->save();

        $token = $this->store->find('selector', $this->clock->now());

        self::assertSame('7', $token?->userId);
        self::assertSame('validator-hash', $token->validatorHash);
        self::assertSame('credential', $token->credential);
        self::assertNull($this->store->find('other', $this->clock->now()));
    }

    public function testAnExpiredTokenIsNotFound(): void
    {
        $this->save();
        $this->clock->advance(600);

        self::assertNull($this->store->find('selector', $this->clock->now()));
    }

    public function testOnlyOneDeleteSucceeds(): void
    {
        $this->save();

        self::assertTrue($this->store->delete('selector'));
        self::assertFalse($this->store->delete('selector'));
        self::assertNull($this->store->find('selector', $this->clock->now()));
    }

    public function testDeleteForUserLeavesOtherUsers(): void
    {
        $this->save('one');
        $this->save('two');
        $this->save('three', '8');

        $this->store->deleteForUser('7');

        self::assertNull($this->store->find('one', $this->clock->now()));
        self::assertNull($this->store->find('two', $this->clock->now()));
        self::assertSame('8', $this->store->find('three', $this->clock->now())?->userId);
    }

    public function testPurgeRemovesExpiredTokens(): void
    {
        $this->save('short', '7', 60);
        $this->save('long', '8', 600);
        $this->clock->advance(60);

        $this->store->purge($this->clock->now());

        self::assertCount(1, $this->entityManager->getRepository(RememberMeToken::class)->findAll());
        self::assertNotNull($this->store->find('long', $this->clock->now()));
    }
}
