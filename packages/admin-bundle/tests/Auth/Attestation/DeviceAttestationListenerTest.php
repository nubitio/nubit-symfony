<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth\Attestation;

use Nubit\AdminBundle\Auth\Attestation\AttestationNonceStore;
use Nubit\AdminBundle\Auth\Attestation\AttestationVerdict;
use Nubit\AdminBundle\Auth\Attestation\DeviceAttestationListener;
use Nubit\AdminBundle\Auth\Attestation\DeviceAttestationVerifierInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

final class DeviceAttestationListenerTest extends TestCase
{
    private AttestationNonceStore $nonces;

    /** @var list<array{string, string, string}> */
    private array $verified = [];

    private bool $phoneIsGenuine = true;

    protected function setUp(): void
    {
        $this->nonces = new AttestationNonceStore(new ArrayAdapter());
    }

    public function testAGenuinePhoneSignsInAndItsNonceIsSpent(): void
    {
        $nonce = $this->nonces->issue();
        $request = $this->login('android', ['nonce' => $nonce, 'platform' => 'android', 'statement' => 'chain']);

        $this->check($request);

        self::assertSame([['android', 'chain', $nonce]], $this->verified);
        $verdict = $request->attributes->get(DeviceAttestationListener::REQUEST_ATTRIBUTE);
        self::assertInstanceOf(AttestationVerdict::class, $verdict);
        self::assertTrue($verdict->trusted);

        // The same statement again: its nonce is gone, and the verifier is not even asked.
        $this->expectException(CustomUserMessageAuthenticationException::class);
        try {
            $this->check($this->login('android', ['nonce' => $nonce, 'platform' => 'android', 'statement' => 'chain']));
        } finally {
            self::assertCount(1, $this->verified);
        }
    }

    public function testEnforceRefusesWhatIsMissingIncompleteStaleOrNotGenuine(): void
    {
        $this->phoneIsGenuine = false;
        $attempts = [
            null,
            'text',
            ['nonce' => $this->nonces->issue()],
            ['nonce' => 'never-issued', 'statement' => 'chain'],
            ['nonce' => $this->nonces->issue(), 'statement' => ''],
            ['nonce' => $this->nonces->issue(), 'statement' => 'chain'],
        ];

        foreach ($attempts as $attestation) {
            try {
                $this->check($this->login('android', $attestation));
                self::fail('Signed in with ' . json_encode($attestation, \JSON_THROW_ON_ERROR));
            } catch (CustomUserMessageAuthenticationException $error) {
                self::assertSame('Device attestation failed.', $error->getMessageKey());
            }
        }

        // Only the last one was worth asking the verifier about.
        self::assertCount(1, $this->verified);
    }

    public function testReportLetsTheSignInGoOnAndSaysWhatItSaw(): void
    {
        $this->phoneIsGenuine = false;
        $request = $this->login('android', null);

        $this->check($request, DeviceAttestationListener::MODE_REPORT);

        $verdict = $request->attributes->get(DeviceAttestationListener::REQUEST_ATTRIBUTE);
        self::assertInstanceOf(AttestationVerdict::class, $verdict);
        self::assertFalse($verdict->trusted);
        self::assertSame(['no attestation was sent'], $verdict->findings);
    }

    public function testOtherClientsAndRequestsThatAreNotASignInAreLeftAlone(): void
    {
        $this->check($this->login(null, null));
        $this->check($this->login('ios', null));
        $this->check($this->login('android', null), isLogin: false);

        self::assertSame([], $this->verified);
        $this->addToAssertionCount(1);
    }

    private function check(
        Request $request,
        string $mode = DeviceAttestationListener::MODE_ENFORCE,
        bool $isLogin = true,
    ): void {
        $stack = new RequestStack();
        $stack->push($request);

        $verifier = new class($this) implements DeviceAttestationVerifierInterface {
            public function __construct(
                private readonly DeviceAttestationListenerTest $test,
            ) {}

            #[\Override]
            public function verify(string $platform, string $statement, string $nonce): AttestationVerdict
            {
                return $this->test->verify($platform, $statement, $nonce);
            }
        };

        $passport = new SelfValidatingPassport(
            new UserBadge('ana@example.com', static fn() => new InMemoryUser('ana@example.com', null)),
        );
        $passport->setAttribute('is_login', $isLogin);

        new DeviceAttestationListener($this->nonces, $verifier, $stack, new NullLogger(), $mode)(
            new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport),
        );
    }

    public function verify(string $platform, string $statement, string $nonce): AttestationVerdict
    {
        $this->verified[] = [$platform, $statement, $nonce];

        return $this->phoneIsGenuine ? AttestationVerdict::trusted() : AttestationVerdict::refused('not genuine');
    }

    private function login(?string $clientType, mixed $attestation): Request
    {
        $body = ['username' => 'ana@example.com', 'password' => 'secret'];
        if (null !== $attestation) {
            $body['attestation'] = $attestation;
        }

        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $clientType) {
            $server['HTTP_X_CLIENT_TYPE'] = $clientType;
        }

        return Request::create(
            '/api/auth/login',
            'POST',
            server: $server,
            content: json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }
}
