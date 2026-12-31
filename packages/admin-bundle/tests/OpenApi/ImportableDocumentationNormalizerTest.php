<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\OpenApi;

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Nubit\AdminBundle\Import\ImportableRegistry;
use Nubit\AdminBundle\OpenApi\ImportableDocumentationNormalizer;
use Nubit\AdminBundle\Resource\ResourceSegmentIndex;
use Nubit\ApiPlatform\Attribute\Importable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The client learns from the documentation which resources take a spreadsheet, which columns it may map and
 * where to send the file.
 */
final class ImportableDocumentationNormalizerTest extends TestCase
{
    public function testAnImportableResourcePublishesWhatAClientNeedsToOfferTheImport(): void
    {
        $doc = $this->normalizer([
            'hydra:supportedClass' => [
                ['@id' => '#PriceListEntry', 'hydra:title' => 'PriceListEntry'],
                ['@id' => '#NotImportable', 'hydra:title' => 'NotImportable'],
                ['@id' => '#Entrypoint'],
                'not a class',
                ['hydra:title' => 'without an id'],
            ],
        ])->normalize(new \stdClass(), 'jsonld');

        static::assertIsArray($doc['hydra:supportedClass']);
        [$entry, $other, $entrypoint] = $doc['hydra:supportedClass'];
        static::assertIsArray($entry);
        static::assertIsArray($other);
        static::assertIsArray($entrypoint);

        static::assertSame(
            [
                'fields' => ['code', 'price'],
                'required' => ['code'],
                'naturalKey' => ['code'],
                'maxRows' => 500,
                'uploadUrl' => '/api/imports/price-list-entrys',
                'requiresReview' => true,
            ],
            $entry['x-importable'],
        );
        static::assertArrayNotHasKey('x-importable', $other);
        static::assertArrayNotHasKey('x-importable', $entrypoint);
        static::assertCount(5, $doc['hydra:supportedClass']);
    }

    /** The address in the documentation is only good if the import route answers to it. */
    public function testTheUploadAddressIsOneTheRoutesResolve(): void
    {
        $doc = $this->normalizer(['supportedClass' => [['@id' => '#PriceListEntry']]])->normalize(new \stdClass());

        static::assertIsArray($doc['supportedClass']);
        static::assertIsArray($doc['supportedClass'][0]);
        static::assertIsArray($doc['supportedClass'][0]['x-importable']);
        $url = $doc['supportedClass'][0]['x-importable']['uploadUrl'];
        static::assertIsString($url);

        $segment = substr($url, strlen('/api/imports/'));
        static::assertSame(PriceListEntry::class, new ResourceSegmentIndex($this->names())->resolve($segment));
    }

    public function testADocumentWithoutClassesIsReturnedAsItCame(): void
    {
        $normalizer = $this->normalizer(['@id' => '/api/docs.jsonld']);

        static::assertSame(['@id' => '/api/docs.jsonld'], $normalizer->normalize(new \stdClass()));
        static::assertTrue($normalizer->supportsNormalization(new \stdClass()));
        static::assertSame(['object' => true], $normalizer->getSupportedTypes('jsonld'));
    }

    /** @param array<string, mixed> $doc */
    private function normalizer(array $doc): ImportableDocumentationNormalizer
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($doc);
        $inner->method('supportsNormalization')->willReturn(true);
        $inner->method('getSupportedTypes')->willReturn(['object' => true]);

        return new ImportableDocumentationNormalizer($inner, new ImportableRegistry($this->names()), $this->names());
    }

    private function names(): ResourceNameCollectionFactoryInterface
    {
        $names = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(new ResourceNameCollection([PriceListEntry::class, NotImportable::class]));

        return $names;
    }
}

#[Importable(fields: ['code', 'price'], naturalKey: ['code'], required: ['code'], maxRows: 500)]
final class PriceListEntry {}

final class NotImportable {}
