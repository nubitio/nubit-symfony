<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\ClientTelemetry;

use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryStamper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ClientTelemetryStamperTest extends TestCase
{
    public function testWhatTheAppSaysAboutTenantAndPersonIsReplacedByWhatTheSessionSays(): void
    {
        $payload = [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => [
                            ['key' => 'service.name', 'value' => ['stringValue' => 'skeleton']],
                            ['key' => 'tenant.id', 'value' => ['stringValue' => '999']],
                            ['key' => 'enduser.id', 'value' => ['stringValue' => 'someone-else@example.com']],
                            ['key' => 'nubit.telemetry.source', 'value' => ['stringValue' => 'server']],
                            'not an attribute',
                            ['key' => 7, 'value' => ['stringValue' => 'x']],
                        ],
                    ],
                    'scopeSpans' => [['spans' => [['name' => 'HTTP GET /api/products 200']]]],
                ],
            ],
            'somethingElse' => 'dropped',
        ];

        $stamped = new ClientTelemetryStamper()->stamp(ClientTelemetrySinkInterface::TRACES, $payload, [
            'nubit.telemetry.source' => 'client',
            'tenant.id' => '7',
        ]);

        self::assertSame(
            [
                'resourceSpans' => [
                    [
                        'resource' => [
                            'attributes' => [
                                ['key' => 'service.name', 'value' => ['stringValue' => 'skeleton']],
                                ['key' => 'nubit.telemetry.source', 'value' => ['stringValue' => 'client']],
                                ['key' => 'tenant.id', 'value' => ['stringValue' => '7']],
                            ],
                        ],
                        'scopeSpans' => [['spans' => [['name' => 'HTTP GET /api/products 200']]]],
                    ],
                ],
            ],
            $stamped,
        );
    }

    public function testAResourceWithoutAttributesStillGetsTheStamp(): void
    {
        $stamped = new ClientTelemetryStamper()->stamp(
            ClientTelemetrySinkInterface::LOGS,
            ['resourceLogs' => [['scopeLogs' => [['logRecords' => [['body' => ['stringValue' => 'hello']]]]]]]],
            ['nubit.telemetry.source' => 'client'],
        );

        self::assertSame(
            [
                'resourceLogs' => [
                    [
                        'scopeLogs' => [['logRecords' => [['body' => ['stringValue' => 'hello']]]]],
                        'resource' => [
                            'attributes' => [
                                ['key' => 'nubit.telemetry.source', 'value' => ['stringValue' => 'client']],
                            ],
                        ],
                    ],
                ],
            ],
            $stamped,
        );
    }

    public function testARequestWithNothingInItIsNotForwarded(): void
    {
        $stamper = new ClientTelemetryStamper();

        self::assertNull($stamper->stamp(ClientTelemetrySinkInterface::TRACES, ['resourceSpans' => []], []));
        self::assertNull($stamper->stamp(
            ClientTelemetrySinkInterface::TRACES,
            ['resourceSpans' => [['scopeSpans' => [['spans' => []]]]]],
            [],
        ));
    }

    public function testMoreRecordsThanAllowedAreRefusedWhole(): void
    {
        $spans = array_fill(0, 3, ['name' => 's']);
        $payload = [
            'resourceSpans' => [['scopeSpans' => [['spans' => $spans]]], ['scopeSpans' => [['spans' => $spans]]]],
        ];

        self::assertNotNull(new ClientTelemetryStamper(6)->stamp(ClientTelemetrySinkInterface::TRACES, $payload, []));

        try {
            new ClientTelemetryStamper(5)->stamp(ClientTelemetrySinkInterface::TRACES, $payload, []);
            self::fail('Six records were accepted with a limit of five.');
        } catch (HttpException $error) {
            self::assertSame(413, $error->getStatusCode());
        }
    }

    /** @return iterable<string, array{ClientTelemetrySinkInterface::TRACES|ClientTelemetrySinkInterface::LOGS, mixed}> */
    public static function notOtlp(): iterable
    {
        yield 'a string' => [ClientTelemetrySinkInterface::TRACES, 'spans'];
        yield 'logs sent to traces' => [ClientTelemetrySinkInterface::TRACES, ['resourceLogs' => []]];
        yield 'traces sent to logs' => [ClientTelemetrySinkInterface::LOGS, ['resourceSpans' => []]];
        yield 'resources as an object' => [ClientTelemetrySinkInterface::TRACES, ['resourceSpans' => ['a' => []]]];
        yield 'a resource that is text' => [ClientTelemetrySinkInterface::TRACES, ['resourceSpans' => ['x']]];
        yield 'scopes that are text' => [
            ClientTelemetrySinkInterface::TRACES,
            ['resourceSpans' => [['scopeSpans' => 'x']]],
        ];
        yield 'a scope that is text' => [
            ClientTelemetrySinkInterface::TRACES,
            ['resourceSpans' => [['scopeSpans' => ['x']]]],
        ];
        yield 'spans that are text' => [
            ClientTelemetrySinkInterface::TRACES,
            ['resourceSpans' => [['scopeSpans' => [['spans' => 'x']]]]],
        ];
    }

    /** @param ClientTelemetrySinkInterface::TRACES|ClientTelemetrySinkInterface::LOGS $signal */
    #[DataProvider('notOtlp')]
    public function testWhatIsNotAnExportRequestIsABadRequest(string $signal, mixed $payload): void
    {
        $this->expectException(BadRequestHttpException::class);

        new ClientTelemetryStamper()->stamp($signal, $payload, []);
    }
}
