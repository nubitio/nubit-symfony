<?php

declare(strict_types=1);

namespace Nubit\TenantBundle\Tests\Command;

use Nubit\Platform\Tenant\Contract\TenantRegistryInterface;
use Nubit\TenantBundle\Command\TenantListCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TenantListCommandTest extends TestCase
{
    public function testEveryTenantIsARowWithWhatIsKnownAboutIt(): void
    {
        $tester = $this->tester([
            [
                'id' => 1,
                'name' => 'acme',
                'primary_domain' => 'acme.example.com',
                'plan' => 'pro',
                'status' => 'active',
            ],
            // A registry that knows less still lists the tenant: the missing columns stay empty.
            ['id' => 2, 'name' => 'globex'],
        ]);

        static::assertSame(Command::SUCCESS, $tester->execute([]));

        $lines = array_values(array_filter(
            explode("\n", $tester->getDisplay()),
            static fn(string $line): bool => str_contains($line, 'acme') || str_contains($line, 'globex'),
        ));
        static::assertCount(2, $lines);
        static::assertMatchesRegularExpression('/1\s+acme\s+acme\.example\.com\s+pro\s+active/', $lines[0]);
        static::assertMatchesRegularExpression('/2\s+globex\s*$/', $lines[1]);
        static::assertMatchesRegularExpression('/ID\s+Name\s+Domain\s+Plan\s+Status/', $tester->getDisplay());
    }

    public function testNoTenantsIsSaidAndIsNotAnError(): void
    {
        $tester = $this->tester([]);

        static::assertSame(Command::SUCCESS, $tester->execute([]));
        static::assertStringContainsString('No tenants provisioned.', $tester->getDisplay());
    }

    /** @param array<int, array<string, mixed>> $tenants */
    private function tester(array $tenants): CommandTester
    {
        $registry = $this->createStub(TenantRegistryInterface::class);
        $registry->method('getTenants')->willReturn($tenants);

        return new CommandTester(new TenantListCommand($registry));
    }
}
