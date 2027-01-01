<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Idempotency;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Makes a write safe to send twice.
 *
 * A client that never got the answer to a POST cannot tell whether the server
 * did the work, so it has to send it again; without this, "again" is a second
 * sale. A client that sends `Idempotency-Key` gets the first answer back
 * instead, for as long as the key is kept.
 *
 * What it promises, and for whom:
 *
 * - Only signed-in requests. A key is private to one person, one host (one
 *   tenant, where the subdomain is the tenant), one method and one path, so
 *   nobody reads an answer by guessing someone else's key.
 * - Only a 2xx is kept. Anything else means the write did not take effect, and
 *   the retry has to run: it may succeed now that the token was renewed, the
 *   permission granted or the form corrected.
 * - The same key with a different body is a mistake of the client and is
 *   refused (422), not silently answered with something it did not ask for.
 * - The same key while the first request is still running is told to wait
 *   (409 with `Retry-After`). If that request never answers, its claim runs
 *   out after `$lockSeconds` and the retry takes over: keep that above the
 *   longest a request may take, or a slow request and its retry both run.
 *
 * Register `onRequest` after the firewall and after whatever selects the
 * tenant's database, and `onResponse` before that database is let go.
 */
final readonly class IdempotencyListener
{
    public const string HEADER = 'Idempotency-Key';
    public const string REPLAYED_HEADER = 'Idempotency-Replayed';

    private const string ATTRIBUTE = '_nubit_idempotency';
    private const array METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** What a replayed answer needs besides its body: how to read it and where the new thing is. */
    private const array KEPT_HEADERS = ['content-type', 'location', 'etag'];

    public function __construct(
        private IdempotencyStoreInterface $store,
        private TokenStorageInterface $tokenStorage,
        private int $ttlSeconds = 86_400,
        private int $lockSeconds = 60,
        private int $maxBodyBytes = 1_048_576,
        private ?ClockInterface $clock = null,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !\in_array($request->getMethod(), self::METHODS, true)) {
            return;
        }

        $key = $request->headers->get(self::HEADER);
        if (null === $key) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUserIdentifier();
        if (null === $user || '' === $user) {
            return;
        }

        if (1 !== preg_match('/^[\x21-\x7E]{1,255}$/', $key)) {
            $event->setResponse(self::problem(
                Response::HTTP_BAD_REQUEST,
                'invalid-idempotency-key',
                'Invalid Idempotency-Key',
                'Idempotency-Key must be 1 to 255 printable ASCII characters without spaces.',
            ));

            return;
        }

        $scope = hash('sha256', implode("\n", [
            $request->getHost(),
            $user,
            $request->getMethod(),
            $request->getPathInfo(),
        ]));
        $fingerprint = self::fingerprint($request);
        $now = $this->now();

        $existing = $this->store->begin(
            $scope,
            $key,
            $fingerprint,
            $now,
            $now->modify(sprintf('+%d seconds', $this->lockSeconds)),
            $now->modify(sprintf('+%d seconds', $this->ttlSeconds)),
        );

        if (null === $existing) {
            $request->attributes->set(self::ATTRIBUTE, [$scope, $key]);

            return;
        }

        if (!hash_equals($existing->fingerprint, $fingerprint)) {
            $event->setResponse(self::problem(
                Response::HTTP_UNPROCESSABLE_ENTITY,
                'idempotency-key-reused',
                'Idempotency-Key reused',
                'This Idempotency-Key was already used for a different request.',
            ));

            return;
        }

        if (!$existing->isCompleted()) {
            $response = self::problem(
                Response::HTTP_CONFLICT,
                'idempotency-key-in-progress',
                'Request in progress',
                'A request with this Idempotency-Key is still being processed.',
            );
            $response->headers->set('Retry-After', '1');
            $event->setResponse($response);

            return;
        }

        $response = new Response($existing->body, (int) $existing->status, $existing->headers);
        $response->headers->set(self::REPLAYED_HEADER, 'true');
        $event->setResponse($response);
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $claim = $request->attributes->get(self::ATTRIBUTE);
        if (!$event->isMainRequest() || !\is_array($claim)) {
            return;
        }

        // Once: a sub-request or a second response event must not store twice.
        $request->attributes->remove(self::ATTRIBUTE);
        /** @var array{string, string} $claim */
        [$scope, $key] = $claim;

        $response = $event->getResponse();
        // A streamed or file response has no content to keep: getContent() is false.
        $body = $response->getContent();

        if (!$response->isSuccessful() || false === $body || \strlen($body) > $this->maxBodyBytes) {
            $this->store->release($scope, $key);

            return;
        }

        $headers = [];
        foreach (self::KEPT_HEADERS as $name) {
            $value = $response->headers->get($name);
            if (null !== $value) {
                $headers[$name] = $value;
            }
        }

        $this->store->complete($scope, $key, $response->getStatusCode(), $headers, $body);
    }

    /**
     * What makes two requests "the same request": the query and the body. A
     * multipart body is not in the raw content, so its fields and the size and
     * name of each file stand in for it.
     */
    private static function fingerprint(Request $request): string
    {
        $parts = [$request->getQueryString() ?? '', $request->getContent()];

        if ('' === $parts[1]) {
            $parts[] = json_encode($request->request->all(), \JSON_THROW_ON_ERROR | \JSON_PARTIAL_OUTPUT_ON_ERROR);
            array_push($parts, ...self::describeFiles($request->files->all()));
        }

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * @param array<array-key, mixed> $files as the request holds them: a file, or lists of them, under each field
     *
     * @return list<string>
     */
    private static function describeFiles(array $files): array
    {
        $described = [];
        foreach ($files as $field => $file) {
            if ($file instanceof UploadedFile) {
                $described[] = $field . ':' . $file->getClientOriginalName() . ':' . (int) $file->getSize();
            } elseif (\is_array($file)) {
                array_push($described, ...self::describeFiles($file));
            }
        }

        return $described;
    }

    private static function problem(int $status, string $type, string $title, string $detail): JsonResponse
    {
        return new JsonResponse(
            ['type' => '/errors/' . $type, 'title' => $title, 'status' => $status, 'detail' => $detail],
            $status,
            ['Content-Type' => 'application/problem+json'],
        );
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }
}
