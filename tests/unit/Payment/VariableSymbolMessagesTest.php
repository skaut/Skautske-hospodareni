<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Payment\Group;
use App\Model\Payment\Group as GroupEntity;
use App\Model\Payment\PaymentService;
use App\Model\Payment\VariableSymbol;
use App\Model\Payment\VariableSymbolSeriesCollision;
use App\Model\User\ReadModel\Queries\ActiveSkautisRoleQuery;
use App\Model\User\ReadModel\Queries\EditableUnitsQuery;
use App\Model\User\SkautisRole;
use Codeception\Test\Unit;
use LogicException;
use Mockery;

use function array_fill_keys;
use function get_debug_type;

final class VariableSymbolMessagesTest extends Unit
{
    private const TROOP = 27267;
    private const OTHER_TROOP = 27268;
    private const UNNAMED_GROUP = 'jiná platební nebo fakturační skupina v rámci stejného bankovního účtu';

    public function testGroupsTheUserMayOpenAreNamed(): void
    {
        $messages = $this->messages([self::TROOP, self::OTHER_TROOP], [
            1 => $this->group(1, 'Tábor', [self::TROOP]),
            2 => $this->group(2, 'Výprava', [self::OTHER_TROOP], GroupEntity::STATE_CLOSED),
        ]);

        self::assertSame('skupina „Tábor“, uzavřená skupina „Výprava“', $messages->occupiedBy($this->collision([1, 2])));
    }

    public function testOtherGroupsAndInvoicesShareOneTextWithoutName(): void
    {
        $messages = $this->messages([self::TROOP], [
            1 => $this->group(1, 'Cizí tábor', [self::OTHER_TROOP]),
            2 => $this->group(2, 'Cizí výprava', [self::OTHER_TROOP]),
            3 => $this->group(3, 'Společná akce', [self::OTHER_TROOP, self::TROOP]),
            4 => null,
        ]);

        self::assertSame(self::UNNAMED_GROUP, $messages->occupiedBy($this->collision([1, 2, 4], true)));
        self::assertSame('skupina „Společná akce“, '.self::UNNAMED_GROUP, $messages->occupiedBy($this->collision([1, 3])));
    }

    public function testRoleWithoutEditRightsSeesNoName(): void
    {
        $messages = $this->messages([], [1 => $this->group(1, 'Tábor', [self::TROOP])]);

        self::assertSame(
            'VS 991045 je na stejném bankovním účtu už obsazený ('.self::UNNAMED_GROUP.'). Nejbližší volný VS je 991047.',
            $messages->occupied($this->collision([1])),
        );
    }

    public function testInvoiceAloneNeedsNoAccessCheck(): void
    {
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldNotReceive('handle');

        $messages = new VariableSymbolMessages(Mockery::mock(PaymentService::class), $queryBus);

        self::assertSame(self::UNNAMED_GROUP, $messages->occupiedBy($this->collision([], true)));
    }

    /**
     * @param list<int>              $editableUnitIds
     * @param array<int, Group|null> $groups
     */
    private function messages(array $editableUnitIds, array $groups): VariableSymbolMessages
    {
        $role = new SkautisRole('vedouciOddil', 'Vedoucí oddílu', self::TROOP, 'Oddíl');
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturnUsing(static function (object $query) use ($role, $editableUnitIds): mixed {
            if ($query instanceof ActiveSkautisRoleQuery) {
                return $role;
            }

            if ($query instanceof EditableUnitsQuery && $query->getRole()->getUnitId() === self::TROOP) {
                return array_fill_keys($editableUnitIds, 'unit');
            }

            throw new LogicException('Unexpected query '.get_debug_type($query));
        });

        $payments = Mockery::mock(PaymentService::class);
        foreach ($groups as $id => $group) {
            $payments->shouldReceive('getGroup')->with($id)->andReturn($group);
        }

        return new VariableSymbolMessages($payments, $queryBus);
    }

    /** @param list<int> $groupIds */
    private function collision(array $groupIds, bool $usedByInvoice = false): VariableSymbolSeriesCollision
    {
        return new VariableSymbolSeriesCollision(
            new VariableSymbol('991045'),
            1,
            new VariableSymbol('991045'),
            $groupIds,
            $usedByInvoice,
            new VariableSymbol('991047'),
        );
    }

    /** @param list<int> $unitIds */
    private function group(int $id, string $name, array $unitIds, string $state = GroupEntity::STATE_OPEN): Group
    {
        return new Group($id, null, $unitIds, null, $name, null, null, null, null, $state, null, '', 1, false, false, null);
    }
}
