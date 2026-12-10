<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth;

use Doctrine\ORM\EntityManagerInterface;
use Nubit\AdminBundle\Auth\DoctrineRefreshTokenStore;
use Nubit\AdminBundle\Entity\RefreshToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class DoctrineRefreshTokenStoreTest extends TestCase
{
    public function testASessionRecordsTheBrowserAndAddressItCameFrom(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/api/auth/login', 'POST', server: [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) Firefox/140.0',
        ]));

        $saved = $this->save($stack);

        static::assertSame('Mozilla/5.0 (Macintosh) Firefox/140.0', $saved->getUserAgent());
        static::assertSame('203.0.113.9', $saved->getIpAddress());
    }

    public function testATokenMintedOutsideARequestRecordsNoClient(): void
    {
        $saved = $this->save(new RequestStack());

        static::assertNull($saved->getUserAgent());
        static::assertNull($saved->getIpAddress());
    }

    private function save(RequestStack $stack): RefreshToken
    {
        $persisted = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em
            ->expects(static::once())
            ->method('persist')
            ->willReturnCallback(static function (object $entity) use (&$persisted): void {
                $persisted = $entity;
            });
        $em->expects(static::once())->method('flush');

        (new DoctrineRefreshTokenStore($em, $stack))->save(
            'jti',
            str_repeat('a', times: 64),
            'ana@example.com',
            new \DateTimeImmutable('+1 day'),
        );

        static::assertInstanceOf(RefreshToken::class, $persisted);

        return $persisted;
    }
}
