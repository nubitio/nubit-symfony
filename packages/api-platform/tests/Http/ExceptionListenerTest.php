<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Tests\Http;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Nubit\ApiPlatform\Http\ExceptionListener;
use Nubit\Platform\Exception\DomainErrorCode;
use Nubit\Platform\Exception\DomainProblemException;
use Nubit\Platform\Exception\ServiceException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ExceptionListenerTest extends TestCase
{
    /**
     * Regression coverage: deleting/updating a row still referenced by a
     * foreign key used to fall through this listener untouched, leaving
     * Symfony's default handling to return a bare 500 with the raw
     * SQLSTATE message. It must now become a 409 with a message a client
     * can display, without leaking the underlying schema in prod.
     */
    public function testForeignKeyConstraintViolationBecomesA409InProd(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ExceptionEvent(
            $kernel,
            Request::create('/api/liquidacions/1', 'DELETE'),
            HttpKernelInterface::MAIN_REQUEST,
            new class('SQLSTATE[23503]: Foreign key violation') extends ForeignKeyConstraintViolationException {
                public function __construct(string $message)
                {
                    // Bypass DriverException::__construct(), which requires a
                    // real Driver\Exception to chain — irrelevant here, this
                    // only needs to be catchable as this exception type.
                    \Exception::__construct($message);
                }
            },
        );

        new ExceptionListener(new NullLogger(), 'prod')($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));

        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(409, $payload['status']);
        self::assertSame(
            'No se puede completar la operación: el registro está siendo referenciado por otro registro.',
            $payload['detail'],
        );
        self::assertArrayNotHasKey('sqlMessage', $payload, 'must not leak the raw SQLSTATE message in prod');
    }

    public function testAMissingParentOnMysqlBecomesA422(): void
    {
        $payload = $this->problemFor(self::foreignKeyViolation(
            'SQLSTATE[23000]: Integrity constraint violation: 1452 Cannot add or update a child row',
            1452,
        ));

        self::assertSame(422, $payload['status']);
        self::assertSame('/errors/foreign-key-missing-reference', $payload['type']);
        self::assertSame(
            'No se puede completar la operación: uno de los datos hace referencia a un registro que no existe.',
            $payload['detail'],
        );
    }

    public function testAStillReferencedRowOnMysqlStaysA409(): void
    {
        $payload = $this->problemFor(self::foreignKeyViolation(
            'SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row',
            1451,
        ));

        self::assertSame(409, $payload['status']);
        self::assertSame('/errors/foreign-key-constraint', $payload['type']);
    }

    public function testAMissingParentOnPostgresqlBecomesA422(): void
    {
        $payload = $this->problemFor(self::foreignKeyViolation(
            'SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table "tenants" violates foreign key constraint',
            7,
        ));

        self::assertSame(422, $payload['status']);
    }

    /**
     * @return array<string, mixed>
     */
    private function problemFor(ForeignKeyConstraintViolationException $exception): array
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/tenants', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );

        new ExceptionListener(new NullLogger(), 'prod')($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));

        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame($payload['status'], $response->getStatusCode());
        self::assertArrayNotHasKey('sqlMessage', $payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private static function foreignKeyViolation(string $message, int $code): ForeignKeyConstraintViolationException
    {
        return new class($message, $code) extends ForeignKeyConstraintViolationException {
            public function __construct(string $message, int $code)
            {
                \Exception::__construct($message, $code);
            }
        };
    }

    public function testForeignKeyConstraintViolationExposesSqlDetailInDev(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ExceptionEvent(
            $kernel,
            Request::create('/api/liquidacions/1', 'DELETE'),
            HttpKernelInterface::MAIN_REQUEST,
            new class('SQLSTATE[23503]: Foreign key violation') extends ForeignKeyConstraintViolationException {
                public function __construct(string $message)
                {
                    \Exception::__construct($message);
                }
            },
        );

        new ExceptionListener(new NullLogger(), 'dev')($event);

        $payload = json_decode((string) $event->getResponse()?->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('SQLSTATE[23503]: Foreign key violation', $payload['sqlMessage']);
    }

    public function testDomainProblemExceptionProducesProblemDetailsWithStableCode(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = new ExceptionEvent(
            $kernel,
            Request::create('/api/sales', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            new DomainProblemException(
                errorCode: DomainErrorCode::SaleCashSessionRequired,
                detail: 'No puedes realizar ventas, no tienes una caja abierta',
                title: 'Cash register session required',
                type: '/errors/sale-cash-session-required',
                action: 'OPEN_CASH_REGISTER',
                numericCode: 1000,
            ),
        );

        new ExceptionListener(new NullLogger(), 'prod')($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));

        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('/errors/sale-cash-session-required', $payload['type']);
        self::assertSame('Cash register session required', $payload['title']);
        self::assertSame(422, $payload['status']);
        self::assertSame('No puedes realizar ventas, no tienes una caja abierta', $payload['detail']);
        self::assertSame('SALE_CASH_SESSION_REQUIRED', $payload['errorCode']);
        self::assertSame('OPEN_CASH_REGISTER', $payload['action']);
        self::assertSame(1000, $payload['numericCode']);
        self::assertSame($payload['detail'], $payload['message']);
    }

    /**
     * Nothing types a code: an exception that wraps a database error carries
     * its SQLSTATE there, as text. Compared as it came, "42S02" passed for a
     * status between 400 and 599 and the typed return turned the error being
     * reported into a TypeError.
     */
    public function testAnExceptionWhoseCodeIsATextIsAnsweredAsABadRequest(): void
    {
        $exception = new class('relation does not exist') extends ServiceException {
            public function __construct(string $message)
            {
                parent::__construct($message);
                // PHP declares no type for it, and PDOException does exactly this.
                // @mago-expect analysis:invalid-property-assignment-value
                $this->code = '42S02';
            }
        };

        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/tenants'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );

        new ExceptionListener(new NullLogger(), 'prod')($event);

        self::assertSame(400, $event->getResponse()?->getStatusCode());
    }

    public function testAServiceExceptionAnsweredWithA4xxIsLoggedAsInfo(): void
    {
        self::assertSame(LogLevel::INFO, $this->logLevelFor(ServiceException::create('Stock insuficiente')));
    }

    public function testAServiceExceptionAnsweredWithA5xxIsStillLoggedAsAnError(): void
    {
        self::assertSame(LogLevel::ERROR, $this->logLevelFor(ServiceException::create('SUNAT no responde', 503)));
    }

    private function logLevelFor(ServiceException $exception): mixed
    {
        $logger = new class extends AbstractLogger {
            /** @var list<mixed> */
            public array $levels = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->levels[] = $level;
            }
        };
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/sales', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );

        new ExceptionListener($logger, 'prod')($event);

        self::assertCount(1, $logger->levels);

        return $logger->levels[0];
    }
}
