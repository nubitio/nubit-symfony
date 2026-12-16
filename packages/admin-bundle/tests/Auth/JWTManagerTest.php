<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth;

use LogicException;
use Nubit\AdminBundle\Auth\JWTManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class JWTManagerTest extends TestCase
{
    private JWTManager $manager;

    protected function setUp(): void
    {
        $this->manager = new JWTManager('test-secret-key-with-32-or-more-chars!', new NullLogger());
    }

    public function testEncodeDecodeRoundTrip(): void
    {
        $token = $this->manager->encode(['username' => 'jane', 'custom' => 42], 3600);

        $payload = $this->manager->decode($token);

        self::assertSame('jane', $payload['username']);
        self::assertSame(42, $payload['custom']);
        self::assertGreaterThan(time(), $payload['exp']);
    }

    public function testVerifyRejectsTamperedToken(): void
    {
        $token = $this->manager->encode(['username' => 'jane'], 3600);
        $tampered = $token . 'x';

        self::assertTrue($this->manager->verify($token));
        self::assertFalse($this->manager->verify($tampered));
    }

    /**
     * Replacing the signing secret must not sign everyone out: a token issued
     * under the old one is still verified, and new ones use the new one.
     */
    public function testATokenSignedWithAPreviousSecretIsStillAccepted(): void
    {
        $before = new JWTManager('the-old-secret-with-32-or-more-chars!!', new NullLogger());
        $after = new JWTManager(
            'the-new-secret-with-32-or-more-chars!!',
            new NullLogger(),
            ['an-even-older-secret-32-or-more-chars!', 'the-old-secret-with-32-or-more-chars!!'],
        );

        $issuedBefore = $before->encode(['username' => 'jane'], 3600);

        self::assertSame('jane', $after->decode($issuedBefore)['username']);
        self::assertFalse($before->verify($after->encode(['username' => 'jane'], 3600)));
    }

    public function testAPreviousSecretDoesNotRescueAnExpiredToken(): void
    {
        $before = new JWTManager('the-old-secret-with-32-or-more-chars!!', new NullLogger());
        $after = new JWTManager(
            'the-new-secret-with-32-or-more-chars!!',
            new NullLogger(),
            [
                'the-old-secret-with-32-or-more-chars!!',
            ],
        );

        $this->expectException(\Firebase\JWT\ExpiredException::class);

        $after->decode($before->encode(['username' => 'jane', 'exp' => time() - 60]));
    }

    public function testATokenUnderNoKnownSecretIsStillRejected(): void
    {
        $stranger = new JWTManager('nobody-ever-configured-this-secret-here', new NullLogger());
        $manager = new JWTManager(
            'the-new-secret-with-32-or-more-chars!!',
            new NullLogger(),
            [
                'the-old-secret-with-32-or-more-chars!!',
            ],
        );

        self::assertFalse($manager->verify($stranger->encode(['username' => 'jane'], 3600)));
    }

    public function testAShortPreviousSecretIsRejected(): void
    {
        $this->expectException(\LogicException::class);

        new JWTManager('the-new-secret-with-32-or-more-chars!!', new NullLogger(), ['too-short']);
    }

    public function testVerifyRejectsTokenFromOtherSecret(): void
    {
        $other = new JWTManager('another-secret-also-32-plus-characters', new NullLogger());
        $token = $other->encode(['username' => 'jane'], 3600);

        self::assertFalse($this->manager->verify($token));
    }

    public function testIsExpired(): void
    {
        $expired = $this->manager->encode(['username' => 'jane', 'exp' => time() - 10]);

        self::assertTrue($this->manager->isExpired($expired));
        self::assertFalse($this->manager->isExpired($this->manager->encode(['username' => 'jane'], 3600)));
    }

    public function testMalformedExpirationClaimIsTreatedAsExpired(): void
    {
        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_THROW_ON_ERROR));
        $payload = self::base64UrlEncode(json_encode(['username' => 'jane', 'exp' => 'tomorrow'], JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac(
            'sha256',
            $header . '.' . $payload,
            'test-secret-key-with-32-or-more-chars!',
            true,
        ));
        $token = $header . '.' . $payload . '.' . $signature;

        self::assertTrue($this->manager->isExpired($token));
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public function testEmptySecretIsRejected(): void
    {
        $this->expectException(LogicException::class);

        new JWTManager('  ', new NullLogger());
    }

    public function testShortSecretIsRejected(): void
    {
        $this->expectException(LogicException::class);

        new JWTManager('too-short', new NullLogger());
    }
}
