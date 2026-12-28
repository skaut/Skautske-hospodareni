<?php

declare(strict_types=1);

namespace App\Model\Payment\ReadModel\QueryHandlers;

use App\Model\Common\Member;
use App\Model\Common\Repositories\IMemberRepository;
use App\Model\Common\UnitId;
use App\Model\Payment\PaymentService;
use App\Model\Payment\ReadModel\Queries\MembersWithoutPaymentInGroupQuery;
use Codeception\Test\Unit;
use Mockery;

final class MembersWithoutPaymentInGroupQueryHandlerTest extends Unit
{
    public function testMembersWithPaymentAreNotReturned(): void
    {
        $unitId = new UnitId(1);
        $groupId = 5;

        $members = Mockery::mock(IMemberRepository::class);
        $members->shouldReceive('findByUnit')
            ->once()
            ->withArgs([$unitId, false])
            ->andReturn([
                new Member(2, 'Cibule', null),
                new Member(1, 'Čenda', null),
                new Member(3, 'Tom', null),
            ]);

        $paymentService = Mockery::mock(PaymentService::class);
        $paymentService->shouldReceive('getPersonsWithActivePayment')
            ->once()
            ->withArgs([$groupId])
            ->andReturn([3]);

        $handler = new MembersWithoutPaymentInGroupQueryHandler($members, $paymentService);

        $result = $handler(new MembersWithoutPaymentInGroupQuery($unitId, $groupId, true));

        self::assertCount(2, $result);

        self::assertSame(2, $result[0]->getId());
        self::assertSame('Cibule', $result[0]->getName());

        self::assertSame(1, $result[1]->getId());
        self::assertSame('Čenda', $result[1]->getName());
    }
}
