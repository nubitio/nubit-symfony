<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Tests\OpenApi;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Nubit\ApiPlatform\OpenApi\TranslatedDocumentationNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TranslatedDocumentationNormalizerTest extends TestCase
{
    /** @param array<mixed> $innerDoc */
    private function makeNormalizer(
        array $innerDoc = [],
        string $apiLocale = 'es',
        ?callable $translateFn = null,
    ): TranslatedDocumentationNormalizer {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($innerDoc);
        $inner->method('supportsNormalization')->willReturn(true);
        $inner->method('getSupportedTypes')->willReturn([]);

        $translator = $this->createStub(TranslatorInterface::class);
        if ($translateFn !== null) {
            $translator->method('trans')->willReturnCallback($translateFn);
        } else {
            // Default: return the key unchanged (no translation)
            $translator->method('trans')->willReturnArgument(0);
        }
        $translator->method('getLocale')->willReturn('es');

        $requestStack = new RequestStack();

        $propMetaFactory = $this->createStub(PropertyMetadataFactoryInterface::class);
        $nameCollFactory = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $nameCollFactory->method('create')->willReturn(new ResourceNameCollection([]));
        $metaCollFactory = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);

        return new TranslatedDocumentationNormalizer(
            inner: $inner,
            translator: $translator,
            requestStack: $requestStack,
            propertyMetadataFactory: $propMetaFactory,
            resourceNameCollectionFactory: $nameCollFactory,
            resourceMetadataCollectionFactory: $metaCollFactory,
            apiLocale: $apiLocale,
        );
    }

    // ── supportsNormalization / getSupportedTypes ──────────────────────────────

    public function testSupportsNormalizationDelegatesToInner(): void
    {
        $normalizer = $this->makeNormalizer();
        self::assertTrue($normalizer->supportsNormalization(new \stdClass()));
    }

    public function testGetSupportedTypesDelegatesToInner(): void
    {
        $normalizer = $this->makeNormalizer();
        self::assertSame([], $normalizer->getSupportedTypes(null));
    }

    // ── normalize — translation key detection ─────────────────────────────────

    public function testNormalizeTranslatesDescriptionKeysInHydraFormat(): void
    {
        $doc = [
            'hydra:supportedClass' => [
                [
                    '@id' => '#UnknownClass',
                    'hydra:supportedProperty' => [
                        [
                            'hydra:description' => 'product.name.label', // looks like translation key
                            'hydra:property' => ['label' => 'name'],
                        ],
                    ],
                ],
            ],
        ];

        $normalizer = $this->makeNormalizer(innerDoc: $doc, apiLocale: 'es', translateFn: static fn(string $key) => $key
            === 'product.name.label'
                ? 'Nombre del producto'
                : $key);

        $result = $normalizer->normalize(new \stdClass());

        $property = self::firstProperty($result, 'hydra:');
        self::assertSame('Nombre del producto', $property['hydra:title']);
    }

    public function testNormalizeDoesNotOverwriteTitleWhenKeyNotTranslated(): void
    {
        // translator returns the key as-is → no translation found → title NOT set
        $doc = [
            'hydra:supportedClass' => [
                [
                    '@id' => '#Foo',
                    'hydra:supportedProperty' => [
                        [
                            'hydra:description' => 'foo.bar.label',
                        ],
                    ],
                ],
            ],
        ];

        $normalizer = $this->makeNormalizer(innerDoc: $doc);
        $result = $normalizer->normalize(new \stdClass());

        $property = self::firstProperty($result, 'hydra:');
        self::assertIsArray($property);
        self::assertArrayNotHasKey('hydra:title', $property);
    }

    public function testNormalizeIgnoresPlainTextDescriptions(): void
    {
        // "The collection of Foo resources" is NOT a translation key (has spaces)
        $doc = [
            'hydra:supportedClass' => [
                [
                    '@id' => '#Foo',
                    'hydra:supportedProperty' => [
                        [
                            'hydra:description' => 'The collection of resources',
                        ],
                    ],
                ],
            ],
        ];

        $normalizer = $this->makeNormalizer(innerDoc: $doc);
        $result = $normalizer->normalize(new \stdClass());

        $property = self::firstProperty($result, 'hydra:');
        self::assertIsArray($property);
        self::assertArrayNotHasKey('hydra:title', $property);
    }

    public function testNormalizeWorksWithUnprefixedKeys(): void
    {
        $doc = [
            'supportedClass' => [
                [
                    '@id' => '#Unknown',
                    'supportedProperty' => [
                        [
                            'description' => 'sale.total.label',
                        ],
                    ],
                ],
            ],
        ];

        $normalizer = $this->makeNormalizer(innerDoc: $doc, translateFn: static fn(string $k) => $k
            === 'sale.total.label'
                ? 'Total de venta'
                : $k);

        $result = $normalizer->normalize(new \stdClass());
        $property = self::firstProperty($result, '');
        self::assertSame('Total de venta', $property['title']);
    }

    // ── resolveLocale ─────────────────────────────────────────────────────────

    public function testFixedApiLocaleIsUsedWhenNotAuto(): void
    {
        // When apiLocale='en', normalize must pass 'en' to translator
        $translatedLocale = null;

        $inner = $this->createStub(NormalizerInterface::class);
        $inner
            ->method('normalize')
            ->willReturn([
                'hydra:supportedClass' => [[
                    '@id' => '#X',
                    'hydra:supportedProperty' => [[
                        'hydra:description' => 'x.label',
                    ]],
                ]],
            ]);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator
            ->method('trans')
            ->willReturnCallback(function (string $key, array $params, string $domain, string $locale) use (
                &$translatedLocale,
            ): string {
                $translatedLocale = $locale;

                return 'Translated';
            });
        $translator->method('getLocale')->willReturn('es');

        $stack = new RequestStack();
        $nameCollFactory = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $nameCollFactory->method('create')->willReturn(new ResourceNameCollection([]));

        $normalizer = new TranslatedDocumentationNormalizer(
            inner: $inner,
            translator: $translator,
            requestStack: $stack,
            propertyMetadataFactory: $this->createStub(PropertyMetadataFactoryInterface::class),
            resourceNameCollectionFactory: $nameCollFactory,
            resourceMetadataCollectionFactory: $this->createStub(ResourceMetadataCollectionFactoryInterface::class),
            apiLocale: 'en',
        );

        $normalizer->normalize(new \stdClass());

        self::assertSame('en', $translatedLocale);
    }

    // ── enum option labels ────────────────────────────────────────────────────

    public function testEnumValuesAreLabelledFromOptionKeys(): void
    {
        $property = $this->normalizeEnumProperty(openapiContext: [
            'enum' => ['online', 'offline', 'maintenance'],
            'x-crud' => ['presentation' => 'badge'],
        ], translations: [
            'server.status.label' => 'Estado',
            'server.status.options.online' => 'En línea',
            'server.status.options.offline' => 'Sin conexión',
        ]);

        self::assertSame(['online', 'offline', 'maintenance'], $property['enum']);
        self::assertSame(
            ['presentation' => 'badge', 'labelByValue' => ['online' => 'En línea', 'offline' => 'Sin conexión']],
            $property['x-crud'],
        );
    }

    public function testAnExplicitLabelWinsAndAKeyInItIsTranslated(): void
    {
        $property = $this->normalizeEnumProperty(openapiContext: [
            'enum' => ['online', 'offline'],
            'x-crud' => ['labelByValue' => ['online' => 'Activo', 'offline' => 'common.state.down']],
        ], translations: [
            'server.status.options.online' => 'En línea',
            'common.state.down' => 'Caído',
        ]);

        self::assertSame(['labelByValue' => ['online' => 'Activo', 'offline' => 'Caído']], $property['x-crud']);
    }

    public function testNoTranslationsLeaveTheHintsUntouched(): void
    {
        $property = $this->normalizeEnumProperty(openapiContext: ['enum' => ['online']], translations: []);

        self::assertArrayNotHasKey('x-crud', $property);
    }

    /**
     * @param array<string, mixed>  $openapiContext
     * @param array<string, string> $translations
     *
     * @return array<string, mixed>
     */
    private function normalizeEnumProperty(array $openapiContext, array $translations): array
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner
            ->method('normalize')
            ->willReturn([
                'hydra:supportedClass' => [[
                    '@id' => '#Server',
                    'hydra:supportedProperty' => [[
                        'hydra:description' => 'server.status.label',
                        'hydra:property' => ['label' => 'status'],
                    ]],
                ]],
            ]);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn(string $key): string => $translations[$key] ?? $key);
        $translator->method('getLocale')->willReturn('es');

        $names = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(new ResourceNameCollection([\stdClass::class]));
        $resources = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $resources->method('create')->willReturn(new ResourceMetadataCollection(\stdClass::class, [new ApiResource(
            shortName: 'Server',
        )]));
        $properties = $this->createStub(PropertyMetadataFactoryInterface::class);
        $properties->method('create')->willReturn(new ApiProperty(openapiContext: $openapiContext));

        $normalizer = new TranslatedDocumentationNormalizer(
            inner: $inner,
            translator: $translator,
            requestStack: new RequestStack(),
            propertyMetadataFactory: $properties,
            resourceNameCollectionFactory: $names,
            resourceMetadataCollectionFactory: $resources,
            apiLocale: 'es',
        );

        /** @var array{'hydra:supportedClass': list<array{'hydra:supportedProperty': list<array<string, mixed>>}>} $doc */
        $doc = $normalizer->normalize(new \stdClass());

        return $doc['hydra:supportedClass'][0]['hydra:supportedProperty'][0];
    }

    /**
     * The first property of the first class of a documentation, under the names of its vocabulary.
     *
     * @return array<array-key, mixed>
     */
    private static function firstProperty(mixed $documentation, string $prefix): array
    {
        self::assertIsArray($documentation);
        $classes = $documentation[$prefix . 'supportedClass'] ?? null;
        self::assertIsArray($classes);
        $class = $classes[0] ?? null;
        self::assertIsArray($class);
        $properties = $class[$prefix . 'supportedProperty'] ?? null;
        self::assertIsArray($properties);
        $property = $properties[0] ?? null;
        self::assertIsArray($property);

        return $property;
    }
}
