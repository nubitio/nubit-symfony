<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use Nubit\AdminBundle\Audit\Entity\AuditLog;
use Nubit\AdminBundle\Export\Entity\ExportJob;
use Nubit\AdminBundle\Export\Message\RunExport;
use Nubit\AdminBundle\Export\Message\RunExportHandler;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Tests\Integration\Fixture\Entity\ImportedProduct;
use Nubit\Tests\Integration\Fixture\Entity\LedgerEntry;
use Nubit\Tests\Integration\Fixture\Entity\Shipment;
use Nubit\Tests\Integration\SignedInTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The routes of the bundle whose answer depends on who is asking: an import session, an export and the history of a
 * row belong to someone, and the routes are the only thing standing between them and everybody else who is signed in.
 *
 * The services behind them have their own suites. These tests are about the door.
 */
final class OwnedEndpointsTest extends SignedInTestCase
{
    private string $workspace = '';

    protected function setUp(): void
    {
        // A fixed place: the directories are part of the configuration, and one kernel is compiled per configuration.
        $this->workspace = sys_get_temp_dir() . '/nubit-owned-endpoints-test';
        new Filesystem()->remove($this->workspace);
        new Filesystem()->mkdir($this->workspace);

        $this->boot(
            [NubitAdminBundle::class],
            [
                'framework' => [
                    'messenger' => [
                        'transports' => ['exports' => 'in-memory://'],
                        'routing' => [RunExport::class => 'exports'],
                    ],
                ],
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                    'imports' => ['enabled' => true, 'directory' => $this->workspace . '/imports'],
                    'export' => [
                        'enabled' => true,
                        'queued' => true,
                        'directory' => $this->workspace . '/exports',
                        'queued_format' => 'csv',
                    ],
                    'audit' => ['enabled' => true],
                ],
            ],
            self::fixtureMapping(),
            $this->signInSecurity(),
        );

        $this->resetSchema();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        new Filesystem()->remove($this->workspace);
    }

    // ── Imports ───────────────────────────────────────────────────────────

    public function testAnImportIsAnalysedCorrectedAndAppliedThroughItsRoutes(): void
    {
        $token = $this->signIn('clerk@example.com');

        $started = $this->send('POST', '/api/imports/imported-products', $token, files: [
            'file' => $this->csv("code;name;price\nA-1;Lamp;10.50\nA-2;Desk;120.00\n"),
        ]);
        self::assertSame(Response::HTTP_CREATED, $started->getStatusCode(), (string) $started->getContent());
        $session = $this->json($started);
        self::assertSame('clerk@example.com', $session['createdBy']);
        self::assertSame('products.csv', $session['filename']);
        self::assertSame(0, $this->countProducts(), 'uploading writes nothing');

        $id = (string) $session['id'];

        // The file calls the first column "code": the person says which field it feeds.
        $remapped = $this->send('PATCH', "/api/imports/{$id}", $token, [
            'mapping' => ['sku' => 0, 'name' => 1, 'price' => 2],
            'numberFormat' => 'dot',
        ]);
        self::assertSame(Response::HTTP_OK, $remapped->getStatusCode(), (string) $remapped->getContent());
        self::assertSame('dot', $this->json($remapped)['numberFormat']);
        self::assertSame(0, $this->countProducts(), 'correcting the mapping writes nothing either');

        $shown = $this->send('GET', "/api/imports/{$id}", $token);
        self::assertSame(Response::HTTP_OK, $shown->getStatusCode());
        self::assertSame($id, $this->json($shown)['id']);
        self::assertNull($this->json($shown)['appliedAt']);

        $confirmed = $this->send('POST', "/api/imports/{$id}/confirm", $token);
        self::assertSame(Response::HTTP_OK, $confirmed->getStatusCode(), (string) $confirmed->getContent());
        self::assertNotNull($this->json($confirmed)['appliedAt']);
        self::assertSame(2, $this->countProducts());
    }

    public function testAnImportSessionIsNotFoundForAnyoneButItsOwnerAndAnAdministrator(): void
    {
        $owner = $this->signIn('owner@example.com');
        $other = $this->signIn('other@example.com');
        $admin = $this->signIn('admin@example.com', ['ROLE_ADMIN']);

        $started = $this->send('POST', '/api/imports/imported-products', $owner, files: [
            'file' => $this->csv("sku;name\nA-1;Lamp\n"),
        ]);
        $id = (string) $this->json($started)['id'];

        self::assertSame(Response::HTTP_NOT_FOUND, $this->send('GET', "/api/imports/{$id}", $other)->getStatusCode());
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->send('POST', "/api/imports/{$id}/confirm", $other)->getStatusCode(),
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->send('PATCH', "/api/imports/{$id}", $other, ['mapping' => [
            'sku' => 1,
        ]])->getStatusCode());
        self::assertSame(0, $this->countProducts(), 'somebody else could not apply it');

        self::assertSame(Response::HTTP_OK, $this->send('GET', "/api/imports/{$id}", $admin)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->send('GET', "/api/imports/{$id}", $owner)->getStatusCode());
    }

    public function testAnImportWithoutAFileOrWithoutASessionIsRefused(): void
    {
        $token = $this->signIn('clerk@example.com');

        $withoutFile = $this->send('POST', '/api/imports/imported-products', $token, ['mapping' => 'not-a-map']);
        self::assertGreaterThanOrEqual(400, $withoutFile->getStatusCode());
        self::assertLessThan(500, $withoutFile->getStatusCode());
        self::assertStringContainsString('multipart field named', (string) $withoutFile->getContent());

        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->send('GET', '/api/imports/00000000-0000-0000-0000-000000000000', $token)->getStatusCode(),
        );
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->send('GET', '/api/imports/00000000-0000-0000-0000-000000000000')->getStatusCode(),
        );
    }

    // ── Exports ───────────────────────────────────────────────────────────

    public function testAnExportIsRequestedFollowedAndDownloadedThroughItsRoutes(): void
    {
        $this->seedLedger(3);
        $token = $this->signIn('clerk@example.com');

        $requested = $this->send('POST', '/api/exports/ledger-entries?order[reference]=asc', $token);
        self::assertSame(Response::HTTP_ACCEPTED, $requested->getStatusCode(), (string) $requested->getContent());
        $job = $this->json($requested);
        $id = (string) $job['id'];
        self::assertSame(ExportJob::STATUS_QUEUED, $job['status']);
        self::assertSame("/api/exports/{$id}/file", $job['downloadUrl']);

        // Not produced yet: the client is told to come back, not handed an empty file.
        $early = $this->send('GET', "/api/exports/{$id}/file", $token);
        self::assertSame(Response::HTTP_ACCEPTED, $early->getStatusCode());
        self::assertSame('5', $early->headers->get('Retry-After'));

        $this->runExport($id);

        $shown = $this->send('GET', "/api/exports/{$id}", $token);
        self::assertSame(Response::HTTP_OK, $shown->getStatusCode());
        self::assertSame(ExportJob::STATUS_READY, $this->json($shown)['status']);
        self::assertSame(3, $this->json($shown)['rowCount']);

        $listed = $this->json($this->send('GET', '/api/exports', $token));
        self::assertIsArray($listed['exports']);
        self::assertCount(1, $listed['exports']);

        ob_start();
        $file = $this->send('GET', "/api/exports/{$id}/file", $token);
        $file->sendContent();
        $bytes = (string) ob_get_clean();

        self::assertSame(Response::HTTP_OK, $file->getStatusCode());
        self::assertStringContainsString('text/csv', (string) $file->headers->get('Content-Type'));
        self::assertMatchesRegularExpression(
            '/^attachment; filename="ledger-entries-\d{8}-\d{6}\.csv"$/',
            (string) $file->headers->get('Content-Disposition'),
        );
        self::assertStringContainsString('reference', $bytes);
        self::assertSame(4, substr_count(trim($bytes), "\n") + 1, 'the header and the three rows');
    }

    public function testAnExportBelongsToWhoeverAskedForIt(): void
    {
        $this->seedLedger(1);
        $owner = $this->signIn('owner@example.com');
        $admin = $this->signIn('admin@example.com', ['ROLE_ADMIN']);

        $id = (string) $this->json($this->send('POST', '/api/exports/ledger-entries', $owner))['id'];
        $this->runExport($id);

        // Not even an administrator: the file is the result of one person's filters and row scope.
        self::assertSame(Response::HTTP_NOT_FOUND, $this->send('GET', "/api/exports/{$id}", $admin)->getStatusCode());
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->send('GET', "/api/exports/{$id}/file", $admin)->getStatusCode(),
        );
        self::assertSame([], $this->json($this->send('GET', '/api/exports', $admin))['exports']);

        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->send('GET', '/api/exports/00000000-0000-0000-0000-000000000000', $owner)->getStatusCode(),
        );
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->send('GET', '/api/exports')->getStatusCode());
    }

    public function testAnExportThatFailedHasNoFileAndItsStatusSaysWhy(): void
    {
        $token = $this->signIn('clerk@example.com');
        $id = (string) $this->json($this->send('POST', '/api/exports/ledger-entries', $token))['id'];

        $job = $this->entityManager()->find(ExportJob::class, $id);
        self::assertInstanceOf(ExportJob::class, $job);
        $job->markFailed('the disk is full');
        $this->entityManager()->flush();

        $response = $this->send('GET', "/api/exports/{$id}/file", $token);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());

        $status = $this->json($this->send('GET', "/api/exports/{$id}", $token));
        self::assertSame(ExportJob::STATUS_FAILED, $status['status']);
        self::assertSame('the disk is full', $status['failureReason']);
    }

    public function testAnExportOfSomethingThatIsNotAResourceIsNotFound(): void
    {
        $token = $this->signIn('clerk@example.com');

        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $this->send('POST', '/api/exports/unicorns', $token)->getStatusCode(),
        );
    }

    // ── Audit trail ───────────────────────────────────────────────────────

    public function testTheHistoryOfARowIsNewestFirstAndLimited(): void
    {
        $shipment = $this->seedShipment(warehouse: 1);
        $this->audit('shipment', (string) $shipment, 'create', []);
        $this->audit('shipment', (string) $shipment, 'update', ['status' => ['before' => 'packed', 'after' => 'sent']]);
        $this->audit('shipment', '999999', 'update', ['status' => ['before' => 'a', 'after' => 'b']]);
        $token = $this->signIn('clerk@example.com', warehouses: [1]);

        $response = $this->send('GET', "/api/audit-trail/shipment/{$shipment}", $token);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $entries = $this->json($response);
        self::assertCount(2, $entries);
        self::assertIsArray($entries[0]);
        self::assertIsArray($entries[1]);
        self::assertSame('update', $entries[0]['action'], 'newest first');
        self::assertSame(['status' => ['before' => 'packed', 'after' => 'sent']], $entries[0]['changes']);
        self::assertSame('create', $entries[1]['action']);
        self::assertSame('auditor@example.com', $entries[1]['user']);
        // An entry without changes is an empty object, not an empty list: the panel reads it by field name.
        self::assertStringContainsString('"changes":{}', (string) $response->getContent());

        self::assertCount(1, $this->json($this->send('GET', "/api/audit-trail/shipment/{$shipment}?limit=1", $token)));
    }

    public function testTheHistoryOfARowOutsideTheCallersScopeIsEmpty(): void
    {
        $shipment = $this->seedShipment(warehouse: 1);
        $this->audit('shipment', (string) $shipment, 'update', ['status' => ['before' => 'packed', 'after' => 'sent']]);
        $elsewhere = $this->signIn('elsewhere@example.com', warehouses: [2]);

        $response = $this->send('GET', "/api/audit-trail/shipment/{$shipment}", $elsewhere);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame([], $this->json($response), 'the history is as unreachable as the row');
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->send('GET', "/api/audit-trail/shipment/{$shipment}")->getStatusCode(),
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function csv(string $contents): UploadedFile
    {
        $path = $this->workspace . '/upload-' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($path, $contents);

        return new UploadedFile($path, 'products.csv', 'text/csv', test: true);
    }

    private function countProducts(): int
    {
        $this->entityManager()->clear();

        return count($this->entityManager()->getRepository(ImportedProduct::class)->findAll());
    }

    private function seedLedger(int $count): void
    {
        $entityManager = $this->entityManager();
        for ($i = 1; $i <= $count; ++$i) {
            $entry = new LedgerEntry();
            $entry->reference = sprintf('REF-%03d', $i);
            $entry->account = 'ACC-1';
            $entityManager->persist($entry);
        }
        $entityManager->flush();
    }

    private function runExport(string $id): void
    {
        $handler = $this->container()->get(RunExportHandler::class);
        self::assertInstanceOf(RunExportHandler::class, $handler);

        $handler(new RunExport($id));
    }

    private function seedShipment(int $warehouse): int
    {
        $shipment = new Shipment();
        $shipment->reference = 'S-' . $warehouse;
        $shipment->warehouse = $warehouse;
        $shipment->status = 'packed';

        $entityManager = $this->entityManager();
        $entityManager->persist($shipment);
        $entityManager->flush();

        return (int) $shipment->getId();
    }

    /**
     * @param 'create'|'delete'|'update'                        $action
     * @param array<string, array{before: mixed, after: mixed}> $changes
     */
    private function audit(string $resource, string $id, string $action, array $changes): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(new AuditLog($resource, $id, $action, $changes, 'auditor@example.com'));
        $entityManager->flush();
    }
}
