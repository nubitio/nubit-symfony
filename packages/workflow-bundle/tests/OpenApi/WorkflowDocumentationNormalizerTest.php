<?php

declare(strict_types=1);

namespace Nubit\WorkflowBundle\Tests\OpenApi;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Doctrine\Persistence\Mapping\ClassMetadataFactory;
use Doctrine\Persistence\ObjectManager;
use Nubit\WorkflowBundle\Attribute\Workflow;
use Nubit\WorkflowBundle\OpenApi\WorkflowDocumentationNormalizer;
use Nubit\WorkflowBundle\Workflow\WorkflowMetadata;
use Nubit\WorkflowBundle\Workflow\WorkflowRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The client draws the buttons of a workflow from the documentation: which field holds the state and which
 * transitions exist.
 */
final class WorkflowDocumentationNormalizerTest extends TestCase
{
    public function testAResourceWithAWorkflowPublishesItsFieldAndTransitions(): void
    {
        $doc = $this->normalizer([
            'hydra:supportedClass' => [
                ['@id' => '#Order', 'hydra:title' => 'Order'],
                ['@id' => '#Memo', 'hydra:title' => 'Memo'],
                ['@id' => '#Entrypoint'],
                'not a class',
                ['hydra:title' => 'without an id'],
            ],
        ])->normalize(new \stdClass(), 'jsonld');

        static::assertIsArray($doc['hydra:supportedClass']);
        [$order, $memo, $entrypoint] = $doc['hydra:supportedClass'];
        static::assertIsArray($order);
        static::assertIsArray($memo);
        static::assertIsArray($entrypoint);

        static::assertIsArray($order['x-workflow']);
        static::assertSame('state', $order['x-workflow']['field']);
        static::assertIsArray($order['x-workflow']['transitions']);
        static::assertCount(2, $order['x-workflow']['transitions']);
        static::assertStringContainsString('"ship"', (string) json_encode($order['x-workflow']['transitions']));
        static::assertStringContainsString('"cancel"', (string) json_encode($order['x-workflow']['transitions']));

        static::assertArrayNotHasKey('x-workflow', $memo);
        static::assertArrayNotHasKey('x-workflow', $entrypoint);
        static::assertCount(5, $doc['hydra:supportedClass']);
    }

    /** API Platform can be configured to drop the `hydra:` prefix. */
    public function testTheUnprefixedDocumentationIsReadToo(): void
    {
        $doc = $this->normalizer(['supportedClass' => [['@id' => '#Order']]])->normalize(new \stdClass());

        static::assertIsArray($doc['supportedClass']);
        static::assertIsArray($doc['supportedClass'][0]);
        static::assertArrayHasKey('x-workflow', $doc['supportedClass'][0]);
    }

    public function testADocumentWithoutClassesIsReturnedAsItCame(): void
    {
        $normalizer = $this->normalizer(['@id' => '/api/docs.jsonld']);

        static::assertSame(['@id' => '/api/docs.jsonld'], $normalizer->normalize(new \stdClass()));
        static::assertTrue($normalizer->supportsNormalization(new \stdClass()));
        static::assertSame(['object' => true], $normalizer->getSupportedTypes('jsonld'));
    }

    /** @param array<string, mixed> $doc */
    private function normalizer(array $doc): WorkflowDocumentationNormalizer
    {
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($doc);
        $inner->method('supportsNormalization')->willReturn(true);
        $inner->method('getSupportedTypes')->willReturn(['object' => true]);

        $classes = [WorkflowedOrder::class, PlainMemo::class];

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
                static fn(string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, [
                    new ApiResource(
                        shortName: WorkflowedOrder::class === $class ? 'Order' : 'Memo',
                        operations: [new GetCollection(
                            uriTemplate: WorkflowedOrder::class === $class ? '/orders' : '/memos',
                        )],
                    ),
                ]),
            );

        return new WorkflowDocumentationNormalizer(
            $inner,
            new WorkflowRegistry($managers, $resources, new WorkflowMetadata()),
            $names,
            $resources,
        );
    }
}

#[Workflow(field: 'state', transitions: [
    'ship' => ['from' => ['paid'], 'to' => 'shipped'],
    'cancel' => ['from' => ['paid', 'shipped'], 'to' => 'cancelled'],
])]
final class WorkflowedOrder {}

final class PlainMemo {}
