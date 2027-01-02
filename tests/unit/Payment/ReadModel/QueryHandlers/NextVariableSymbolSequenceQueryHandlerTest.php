<?php

declare(strict_types=1);

namespace App\Model\Payment\ReadModel\QueryHandlers;

use App\Model\Common\Services\QueryBus;
use App\Model\Payment\Group;
use App\Model\Payment\ReadModel\Queries\NextVariableSymbolSequenceQuery;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\VariableSymbol;
use App\Model\Unit\ReadModel\Queries\UnitQuery;
use App\Model\Unit\Unit;
use Codeception\Test\Unit as TestCase;
use DateTimeImmutable;
use Mockery as m;

use function array_fill;
use function array_merge;

class NextVariableSymbolSequenceQueryHandlerTest extends TestCase
{
    private const YEAR = '17';
    private const UNIT_ID = 1;

    public function testWithZeroGroups(): void
    {
        $this->assertReturnsVariableSymbol(self::YEAR.'11101001', 0, '111');
    }

    public function testUnitWithMoreThanOrEqualTo99GroupsReturnsNull(): void
    {
        $this->assertReturnsVariableSymbol(null, 99, '111');
    }

    public function testUnitWithDashInRegistratioNumber(): void
    {
        $this->assertReturnsVariableSymbol(self::YEAR.'14166001', 65, '14-1');
    }

    public function testUnitWithShortRegistrationNumber(): void
    {
        $this->assertReturnsVariableSymbol(self::YEAR.'01402001', 1, '014');
    }

    public function testWithLongRegistrationNumber(): void
    {
        $this->assertReturnsVariableSymbol(self::YEAR.'14102001', 1, '014-1');
    }

    /** Two groups are left of three, so their number leads to the series the last one already has. */
    public function testSeriesOfAnotherGroupIsSkippedAfterSomeGroupWasRemoved(): void
    {
        $this->assertReturnsVariableSymbol(self::YEAR.'11104001', 2, '111', self::YEAR.'11103001');
    }

    private function assertReturnsVariableSymbol(?string $expectedSymbol, int $groupsCount, string $unitRegistrationNumber, ?string $usedSymbol = null): void
    {
        $unitDTO = m::mock(Unit::class, ['getShortRegistrationNumber' => $unitRegistrationNumber]);

        $queryBus = m::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')
            ->withArgs(static function (UnitQuery $query) {
                return $query->getUnitId() === self::UNIT_ID;
            })
            ->andReturn($unitDTO);

        $groupRepository = m::mock(IGroupRepository::class);

        $now = (new DateTimeImmutable())->setDate((int) self::YEAR, 1, 1);

        $groups = array_merge(
            array_fill(0, $groupsCount, $this->mockGroup($now, $usedSymbol)),
            // add some groups from different year to test that these are filtered out
            array_fill(0, 10, $this->mockGroup($now->modify('- 1 year'))),
        );

        $groupRepository->shouldReceive('findByUnits')
            ->withArgs([[1], false])
            ->andReturn($groups);

        $handler = new NextVariableSymbolSequenceQueryHandler($groupRepository, $queryBus);

        $actualSymbol = $handler(new NextVariableSymbolSequenceQuery(self::UNIT_ID, $now->setTime(1, 1, 1)));

        $this->assertEquals($expectedSymbol !== null ? new VariableSymbol($expectedSymbol) : null, $actualSymbol);
    }

    private function mockGroup(DateTimeImmutable $time, ?string $nextVariableSymbol = null): Group
    {
        return m::mock(Group::class, [
            'getCreatedAt' => $time,
            'getPaymentDefaults' => new Group\PaymentDefaults(
                null,
                null,
                null,
                $nextVariableSymbol === null ? null : new VariableSymbol($nextVariableSymbol),
            ),
        ]);
    }
}
