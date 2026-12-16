<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth;

use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use LogicException;
use Psr\Log\LoggerInterface;

final readonly class JWTManager implements JWTManagerInterface
{
    private const string JWT_ALGORITHM = 'HS256';

    /**
     * @param list<string> $previousSecrets Secrets tokens may still be verified with, never signed with.
     *                                      They are what makes the signing key replaceable: move the
     *                                      old secret here, set the new one, and sessions issued under
     *                                      the old one keep working until their refresh token expires.
     */
    public function __construct(
        private string $secret,
        private LoggerInterface $logger,
        private array $previousSecrets = [],
    ) {
        if (strlen(trim($this->secret)) < 32) {
            throw new LogicException(
                'JWT secret must be at least 32 bytes for HS256. Configure APP_SECRET (or nubit_admin.auth.secret) accordingly.',
            );
        }

        foreach ($this->previousSecrets as $previousSecret) {
            if (strlen(trim($previousSecret)) < 32) {
                throw new LogicException(
                    'Every entry of nubit_admin.auth.previous_secrets must be at least 32 bytes: a shorter one was never a valid signing secret.',
                );
            }
        }
    }

    /**
     * No-op warm-up call used by AppSecretBootListener to force eager instantiation
     * when JWTManager is behind a Symfony lazy-service proxy.
     * The real side-effect is the LogicException thrown in __construct() when
     * APP_SECRET is empty — this method itself does nothing.
     */
    public function ping(): void
    {
        // Intentional no-op.
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encode(array $payload, ?int $expiresIn = null): string
    {
        if ($expiresIn !== null) {
            $payload['exp'] = time() + $expiresIn;
        }

        return JWT::encode($payload, $this->secret, self::JWT_ALGORITHM);
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(string $token): array
    {
        try {
            return self::decodeWith($token, $this->secret);
        } catch (SignatureInvalidException $invalidSignature) {
            // Only a signature mismatch is worth another key. An expired or
            // malformed token is expired or malformed under every secret.
            foreach ($this->previousSecrets as $previousSecret) {
                try {
                    return self::decodeWith($token, $previousSecret);
                } catch (SignatureInvalidException) {
                    continue;
                }
            }

            throw $invalidSignature;
        }
    }

    public function verify(string $token): bool
    {
        try {
            $this->decode($token);
            return true;
        } catch (Exception $e) {
            $this->logger->error('Invalid JWT token', ['exception' => $e]);
            return false;
        }
    }

    public function isExpired(string $token): bool
    {
        try {
            $payload = $this->decode($token);

            $expiresAt = self::numericClaim($payload, 'exp');
            if (null === $expiresAt) {
                return array_key_exists('exp', $payload);
            }

            return time() > $expiresAt;
        } catch (Exception $e) {
            $this->logger->error('Invalid JWT token', ['exception' => $e]);
            return true;
        }
    }

    /** @return array<string, mixed> */
    private static function decodeWith(string $token, #[\SensitiveParameter] string $secret): array
    {
        /** @var array<string, mixed> $claims */
        $claims = get_object_vars(JWT::decode($token, new Key($secret, self::JWT_ALGORITHM)));

        return $claims;
    }

    /** @param array<array-key, mixed> $payload */
    private static function numericClaim(array $payload, string $name): int|float|null
    {
        if (is_int($payload[$name] ?? null) || is_float($payload[$name] ?? null)) {
            return $payload[$name];
        }

        return null;
    }
}
