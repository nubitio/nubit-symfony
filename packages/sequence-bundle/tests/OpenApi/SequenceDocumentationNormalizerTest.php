<?php

declare(strict_types=1);

namespace Nubit\SequenceBundle\Tests\OpenApi;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\ClassMetadataFactory;
use Doctrine\Persistence\ObjectManager;
use Nubit\SequenceBundle\Attribute\Sequence;
use Nubit\SequenceBundle\OpenApi\SequenceDocumentationNormalizer;
use Nubit\SequenceBundle\Sequence\SequenceMetadata;
use Nubit\SequenceBundle\Sequence\SequenceRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The client learns that a field is numbered by the server from the documentation, so it can show the field
 * read-only instead of asking the person for a number the server will replace.
 */
final class SequenceDocumentationNormalizerTest extends TestCase
{
    public function testAResourceWithASequenceSaysSoInTheDocumentation(): void
    {
        $doc = $this->normalizer([
            'hydra:supportedClass' => [
                ['@id' => '#Bill', 'hydra:title' => 'Bill'],
                ['@id' => '#Note', 'hydra:title' => 'Note'],
                ['@id' => '#Entrypoint'],
                'not a class',
                ['hydra:title' => 'without an id'],
            ],
        ])->normalize(new \stdClass(), 'jsonld');

        static::assertIsArray($doc['hydra:supportedClass']);
        [$bill, $note, $entrypoint] = $doc['hydra:supportedClass'];
        static::assertIsArray($bill);
        static::assertIsArray($note);
        static::assertIsArray($entrypoint);

        static::assertSame(
            ['field' => 'number', 'name' => 'bill', 'prefix' => 'B-', 'padding' => 4, 'scope' => []],
            $bill['x-sequence'],
        );
        static::assertArrayNotHasKey('x-sequence', $note);
        static::assertArrayNotHasKey('x-sequence', $entrypoint, 'a class that is not a resource is left as it came');
        static::assertCount(5, $doc['hydra:supportedClass']);
    }

    /** API Platform can be configured to drop the `hydra:` prefix. */
    public function testTheUnprefixedDocumentationIsReadToo(): void
    {
        $doc = $this->normalizer(['supportedClass' => [['@id' => '#Bill']]])->normalize(new \stdClass());

        static::assertIsArray($doc['supportedClass']);
        static::assertIsArray($doc['supportedClass'][0]);
        static::assertArrayHasKey('x-sequence', $doc['supportedClass'][0]);
    }

    public function testADocumentWithoutClassesIsReturnedAsItCame(): void
    {
        $normalizer = $this->normalizer(['@id' => '/api/docs.jsonld']);

        static::assertSame(['@id' => '/api/docs.jsonld'], $normalizer->normalize(new \stdClass()));
        static::assertTrue($normalizer->supportsNormalization(new \stdClass()));
        static::assertSame(['object' => true], $normalizer->getSupportedTypes('jsonld'));
    }

    /** @param array<string, mixed> $doc */
    private function normalizer(array $doc): SequenceDocumentationNormalizer
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($doc);
        $inner->method('supportsNormalization')->willReturn(true);
        $inner->method('getSupportedTypes')->willReturn(['object' => true]);

        $classes = [SequencedBill::class, PlainNote::class];

        $entities = [];
        foreach ($classes as $class) {
            $metadata = $this->createStub(ClassMetadata::class);
            $metadata->method('getName')->willReturn($class);
            $entities[] = $metadata;
        }
        $metadataFactory = $this->createStub(ClassMetadataFactory::class);
        $metadataFactory->method('getAllMetadata')->willReturn($entities);
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getMetadataFactory')->willReturn($metadataFactory);
        $managers = $this->createStub(ManagerRegistry::class);
        $managers->method('getManagers')->willReturn([$manager]);

        $names = $this->createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(new ResourceNameCollection($classes));

        // The name a resource is published under is not always the name of its class.
        $resources = $this->createStub(ResourceMetadataCollectionFactoryInterface::class);
        $resources
            ->method('create')
            ->willReturnCallback(
                static fn(
                    string $class,
                ): ResourceMetadataCollection => new ResourceMetadataCollection($class, [new ApiResource(
                    shortName: SequencedBill::class === $class ? 'Bill' : 'Note',
                )]),
            );

        return new SequenceDocumentationNormalizer(
            $inner,
            new SequenceRegistry($managers, new SequenceMetadata()),
            $names,
            $resources,
        );
    }
}

#[Sequence(field: 'number', name: 'bill', prefix: 'B-', padding: 4)]
final class SequencedBill {}

final class PlainNote {}
