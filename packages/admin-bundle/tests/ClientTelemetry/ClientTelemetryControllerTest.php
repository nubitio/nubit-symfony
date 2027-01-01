<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\ClientTelemetry;

use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryStamper;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryUnavailable;
use Nubit\AdminBundle\ClientTelemetry\Controller\ClientTelemetryController;
use Nubit\AdminBundle\Identity\AttemptLimiter;
use Nubit\Platform\Tenant\Context\TenantContext;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class ClientTelemetryControllerTest extends TestCase
{
    private const string TRACES = '{"resourceSpans":[{"resource":{"attributes":[{"key":"tenant.id","value":{"stringValue":"999"}}]},"scopeSpans":[{"spans":[{"name":"HTTP GET /api/products 200"}]}]}]}';
    private const string LOGS = '{"resourceLogs":[{"scopeLogs":[{"logRecords":[{"body":{"stringValue":"hello"}}]}]}]}';

    /** @var list<array{string, array<string, mixed>}> */
    private array $exports = [];

    private bool $collectorDown = false;

    /** @var list<string> */
    private array $warnings = [];

    private TenantContext $tenant;

    protected function setUp(): void
    {
        $this->tenant = new TenantContext();
    }

    public function testTracesAndLogsAreForwardedUnderTheTenantOfTheSession(): void
    {
        $this->tenant->setTenant(7, 'Acme', 'acme.example.com', null);
        $controller = $this->controller();

        $traces = $controller->traces($this->request(self::TRACES));
        $logs = $controller->logs($this->request(self::LOGS));

        self::assertSame(200, $traces->getStatusCode());
        self::assertSame('{}', $traces->getContent());
        self::assertSame(200, $logs->getStatusCode());
        self::assertSame(['traces', 'logs'], array_column($this->exports, 0));
        // The tenant the app claimed (999) is gone; the one of the session is there.
        self::assertSame(
            [
                'resourceSpans' => [
                    [
                        'resource' => [
                            'attributes' => [
                                ['key' => 'nubit.telemetry.source', 'value' => ['stringValue' => 'client']],
                                ['key' => 'tenant.id', 'value' => ['stringValue' => '7']],
                            ],
                        ],
                        'scopeSpans' => [['spans' => [['name' => 'HTTP GET /api/products 200']]]],
                    ],
                ],
            ],
            $this->exports[0][1],
        );
    }

    public function testThePersonIsNamedOnlyWhenTheApplicationAskedForIt(): void
    {
        $this->controller()->traces($this->request(self::TRACES));
        $this->controller(identifyUsers: true)->traces($this->request(self::TRACES));

        self::assertStringNotContainsString('enduser.id', json_encode($this->exports[0][1], \JSON_THROW_ON_ERROR));
        self::assertStringContainsString('{"key":"enduser.id","value":{"stringValue":"ana@example.com"}}', json_encode(
            $this->exports[1][1],
            \JSON_THROW_ON_ERROR,
        ));
    }

    public function testAnEmptyExportIsTakenAndNotForwarded(): void
    {
        $answer = $this->controller()->traces($this->request('{"resourceSpans":[]}'));

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame([], $this->exports);
    }

    public function testACollectorThatIsDownIsALaterNotAnError(): void
    {
        $this->collectorDown = true;

        $answer = $this->controller()->logs($this->request(self::LOGS));

        self::assertSame(503, $answer->getStatusCode());
        self::assertSame('60', $answer->headers->get('Retry-After'));
        self::assertCount(1, $this->warnings);
    }

    public function testTooBigNotJsonAndNotOtlpAreRefusedBeforeTheCollector(): void
    {
        $controller = $this->controller(maxBodyBytes: 64);

        try {
            $controller->traces($this->request(self::TRACES));
            self::fail('A body over the limit was accepted.');
        } catch (HttpException $error) {
            self::assertSame(413, $error->getStatusCode());
        }

        foreach (['{"resourceSpans":', '"text"', '{"resourceLogs":[]}'] as $body) {
            try {
                $controller->traces($this->request($body));
                self::fail('Accepted: ' . $body);
            } catch (BadRequestHttpException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $this->exports);
    }

    public function testOnePersonCannotFloodTheCollector(): void
    {
        $controller = $this->controller(limit: 2);
        $controller->logs($this->request(self::LOGS));
        $controller->logs($this->request(self::LOGS));

        try {
            $controller->logs($this->request(self::LOGS));
            self::fail('A third request in the same minute was accepted.');
        } catch (TooManyRequestsHttpException $error) {
            self::assertSame('60', (string) ($error->getHeaders()['Retry-After'] ?? ''));
        }

        // Somebody else is not held back by it.
        $this->controller(limit: 2, user: 'luis@example.com')->logs($this->request(self::LOGS));
        self::assertCount(3, $this->exports);
    }

    public function testNobodySignedInIsRefused(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->controller(user: null)->traces($this->request(self::TRACES));
    }

    private ?ArrayAdapter $cache = null;

    private function controller(
        int $maxBodyBytes = 262_144,
        bool $identifyUsers = false,
        int $limit = 60,
        ?string $user = 'ana@example.com',
    ): ClientTelemetryController {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn(null === $user ? null : new InMemoryUser($user, null));

        $sink = new class($this) implements ClientTelemetrySinkInterface {
            public function __construct(
                private readonly ClientTelemetryControllerTest $test,
            ) {}

            #[\Override]
            public function export(string $signal, array $payload): void
            {
                $this->test->receive($signal, $payload);
            }
        };

        $logger = new class($this) extends AbstractLogger {
            public function __construct(
                private readonly ClientTelemetryControllerTest $test,
            ) {}

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->test->warn((string) $message);
            }
        };

        return new ClientTelemetryController(
            $sink,
            new ClientTelemetryStamper(),
            $security,
            $this->tenant,
            new AttemptLimiter($this->cache ??= new ArrayAdapter(), $limit, 60),
            $logger,
            $maxBodyBytes,
            $identifyUsers,
        );
    }

    /** @param array<string, mixed> $payload */
    public function receive(string $signal, array $payload): void
    {
        if ($this->collectorDown) {
            throw new ClientTelemetryUnavailable('down');
        }

        $this->exports[] = [$signal, $payload];
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    private function request(string $body): Request
    {
        return Request::create('https://acme.example.com/api/telemetry/v1/traces', 'POST', content: $body);
    }
}
