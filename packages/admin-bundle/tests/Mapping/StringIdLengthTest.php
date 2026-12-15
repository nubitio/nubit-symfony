<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Mapping;

use Doctrine\ORM\Mapping\Column;
use Nubit\AdminBundle\Document\Entity\IssuedDocument;
use Nubit\AdminBundle\Export\Entity\ExportJob;
use Nubit\AdminBundle\Import\Entity\ImportSession;
use Nubit\AdminBundle\Media\Entity\Media;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A string id needs an explicit length: Doctrine gives the id column itself 255, but a join column an application
 * points at it with copies the length only when the mapping sets one, and DBAL refuses a VARCHAR without one, so
 * `doctrine:schema:validate` fails in the application ('Column "imagen" has invalid type').
 */
final class StringIdLengthTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function entities(): iterable
    {
        yield 'Media' => [Media::class];
        yield 'IssuedDocument' => [IssuedDocument::class];
        yield 'ImportSession' => [ImportSession::class];
        yield 'ExportJob' => [ExportJob::class];
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('entities')]
    public function testTheIdIsMappedWithALength(string $entity): void
    {
        $attributes = (new ReflectionProperty($entity, 'id'))->getAttributes(Column::class);
        self::assertCount(1, $attributes);

        self::assertSame(255, $attributes[0]->newInstance()->length);
    }
}
