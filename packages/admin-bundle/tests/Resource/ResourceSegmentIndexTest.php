<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Resource;

use ApiPlatform\Metadata\Operation\PathSegmentNameGeneratorInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Nubit\AdminBundle\Resource\ResourceSegmentIndex;
use Nubit\AdminBundle\Tests\Resource\Fixture\Category;
use Nubit\AdminBundle\Tests\Resource\Fixture\LedgerEntry;
use Nubit\Platform\Exception\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResourceSegmentIndexTest extends TestCase
{
    /** @return iterable<string, array{string, class-string}> */
    public static function segments(): iterable
    {
        yield 'short name' => ['ledgerentry', LedgerEntry::class];
        yield 'dashed' => ['ledger-entry', LedgerEntry::class];
        yield 'snake' => ['ledger_entry', LedgerEntry::class];
        yield 'the plural API Platform writes' => ['ledger_entries', LedgerEntry::class];
        yield 'the same plural, dashed' => ['ledger-entries', LedgerEntry::class];
        yield 'a plural that is not an added s' => ['categories', Category::class];
        yield 'the naive plural still answers' => ['categorys', Category::class];
        yield 'whatever the case and the spaces' => [' Categories ', Category::class];
    }

    /** @param class-string $class */
    #[DataProvider('segments')]
    public function testASegmentIsResolvedInEverySpellingAClientMayHaveSeen(string $segment, string $class): void
    {
        $index = $this->index();

        static::assertTrue($index->knows($segment));
        static::assertSame($class, $index->resolve($segment));
    }

    /**
     * The point of the index: a class name is never a segment, so a caller cannot name any class of the
     * application and have it exported.
     */
    public function testAClassNameIsNotASegment(): void
    {
        $index = $this->index();

        static::assertFalse($index->knows(Category::class));
        static::assertFalse($index->knows('unicorns'));

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No published resource is addressed as "unicorns".');
        $index->resolve('unicorns');
    }

    public function testTheSegmentOfAConfiguredGeneratorIsKnownToo(): void
    {
        $generator = new class implements PathSegmentNameGeneratorInterface {
            public function getSegmentName(string $name, bool $collection = true): string
            {
                return 'Todas-' . $name;
            }
        };

        $index = $this->index($generator);

        static::assertSame(Category::class, $index->resolve('todas-category'));
        static::assertSame(Category::class, $index->resolve('categories'), 'the usual spellings stay');
    }

    private function index(?PathSegmentNameGeneratorInterface $generator = null): ResourceSegmentIndex
    {
        $names = new class implements ResourceNameCollectionFactoryInterface {
            public function create(): ResourceNameCollection
            {
                return new ResourceNameCollection([LedgerEntry::class, Category::class]);
            }
        };

        return new ResourceSegmentIndex($names, $generator);
    }
}
