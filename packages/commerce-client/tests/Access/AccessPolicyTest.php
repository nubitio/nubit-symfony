<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Access;

use Nubit\CommerceClient\Access\AccessPolicy;
use Nubit\CommerceClient\Access\AccessState;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use PHPUnit\Framework\TestCase;

final class AccessPolicyTest extends TestCase
{
    private const string NOW = '2026-12-13 10:00:00';

    private static function state(?string $status, ?string $trialEnd): AccessState
    {
        $subscriber = new FakeSubscriber(
            status: $status,
            trialEnd: null === $trialEnd ? null : new \DateTimeImmutable($trialEnd),
        );

        return (new AccessPolicy())->state($subscriber, new \DateTimeImmutable(self::NOW));
    }

    public function testATrialIsReadOnlyOnceItEnds(): void
    {
        self::assertSame(AccessState::Trialing, self::state(null, '2026-12-14 10:00:00'));
        self::assertSame(AccessState::TrialExpired, self::state(null, '2026-12-13 09:59:59'));
        self::assertTrue(AccessState::TrialExpired->isReadOnly());
        self::assertFalse(AccessState::Trialing->isReadOnly());
    }

    public function testAPausedSubscriptionIsReadOnlyLikeASuspendedOne(): void
    {
        self::assertSame(AccessState::Lapsed, self::state('paused', null));
        self::assertSame(AccessState::Lapsed, self::state('paused', '2026-12-20 10:00:00'));
    }

    public function testACheckoutNotPaidYetLeavesTheTrialInCharge(): void
    {
        self::assertSame(AccessState::Trialing, self::state('pending', '2026-12-14 10:00:00'));
        self::assertSame(AccessState::TrialExpired, self::state('pending', '2026-12-01 10:00:00'));
    }

    public function testPayingBeatsAnOldTrialDate(): void
    {
        self::assertSame(AccessState::Active, self::state('active', '2026-12-01 10:00:00'));
        self::assertSame(AccessState::PastDue, self::state('past_due', '2026-12-01 10:00:00'));
        self::assertFalse(
            AccessState::PastDue->isReadOnly(),
            'the ERP chases the payment and suspends on its own schedule',
        );
    }

    public function testALapsedSubscriptionIsReadOnlyEvenWithinTrialDates(): void
    {
        self::assertSame(AccessState::Lapsed, self::state('suspended', '2026-12-20 10:00:00'));
        self::assertSame(AccessState::Lapsed, self::state('canceled', null));
        self::assertTrue(AccessState::Lapsed->isReadOnly());
    }

    public function testACustomerSetUpByHandIsNotRestricted(): void
    {
        self::assertSame(AccessState::Unmanaged, self::state(null, null));
        self::assertFalse(AccessState::Unmanaged->isReadOnly());
    }
}
