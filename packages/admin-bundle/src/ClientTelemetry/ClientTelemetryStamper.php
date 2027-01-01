<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\ClientTelemetry;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Checks an OTLP/JSON export request sent by an app, and marks where it came from.
 *
 * What a phone says about itself is a claim. The attributes that say who and
 * which tenant are written here, from the session, over whatever the app put
 * there: otherwise anyone with a session could file telemetry under another
 * tenant's name.
 */
final readonly class ClientTelemetryStamper
{
    public const string SOURCE_ATTRIBUTE = 'nubit.telemetry.source';
    public const string TENANT_ATTRIBUTE = 'tenant.id';
    public const string USER_ATTRIBUTE = 'enduser.id';

    private const array SHAPES = [
        ClientTelemetrySinkInterface::TRACES => ['resourceSpans', 'scopeSpans', 'spans'],
        ClientTelemetrySinkInterface::LOGS => ['resourceLogs', 'scopeLogs', 'logRecords'],
    ];

    public function __construct(
        private int $maxRecords = 512,
    ) {}

    /**
     * @param ClientTelemetrySinkInterface::TRACES|ClientTelemetrySinkInterface::LOGS $signal
     * @param array<string, string> $stamp attributes written on every resource
     *
     * @return array<string, mixed>|null the request to forward; null when it carries nothing
     */
    public function stamp(string $signal, mixed $payload, array $stamp): ?array
    {
        [$resourcesKey, $scopesKey, $recordsKey] = self::SHAPES[$signal];

        if (
            !\is_array($payload)
            || !\is_array($payload[$resourcesKey] ?? null)
            || !array_is_list($payload[$resourcesKey])
        ) {
            throw new BadRequestHttpException(sprintf('Expected an OTLP/JSON body with a "%s" list.', $resourcesKey));
        }

        $records = 0;
        $resources = [];
        foreach ($payload[$resourcesKey] as $entry) {
            if (!\is_array($entry)) {
                throw new BadRequestHttpException(sprintf('Every entry of "%s" must be an object.', $resourcesKey));
            }

            $scopes = $entry[$scopesKey] ?? [];
            if (!\is_array($scopes)) {
                throw new BadRequestHttpException(sprintf('"%s" must be a list.', $scopesKey));
            }
            foreach ($scopes as $scope) {
                $list = \is_array($scope) ? $scope[$recordsKey] ?? [] : null;
                if (!\is_array($list)) {
                    throw new BadRequestHttpException(sprintf('"%s" must be a list.', $recordsKey));
                }
                $records += \count($list);
            }

            $resource = \is_array($entry['resource'] ?? null) ? $entry['resource'] : [];
            $resource['attributes'] = self::attributes($resource['attributes'] ?? [], $stamp);
            $entry['resource'] = $resource;
            $resources[] = $entry;
        }

        if ($records > $this->maxRecords) {
            throw new HttpException(413, sprintf('At most %d records per request.', $this->maxRecords));
        }

        return 0 === $records ? null : [$resourcesKey => $resources];
    }

    /**
     * @param array<string, string> $stamp
     *
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private static function attributes(mixed $sent, array $stamp): array
    {
        $kept = [];
        foreach (\is_array($sent) ? $sent : [] as $attribute) {
            if (
                !\is_array($attribute)
                || !\is_string($attribute['key'] ?? null)
                || !\is_array($attribute['value'] ?? null)
                || \in_array(
                    $attribute['key'],
                    [self::SOURCE_ATTRIBUTE, self::TENANT_ATTRIBUTE, self::USER_ATTRIBUTE],
                    true,
                )
            ) {
                continue;
            }
            /** @var array<string, mixed> $value */
            $value = $attribute['value'];
            $kept[] = ['key' => $attribute['key'], 'value' => $value];
        }

        foreach ($stamp as $key => $value) {
            $kept[] = ['key' => $key, 'value' => ['stringValue' => $value]];
        }

        return $kept;
    }
}
