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
use LogicException;
use Nette\Utils\Strings;

use function array_filter;
use function array_map;
use function count;
use function in_array;
use function ltrim;
use function str_replace;

class NextVariableSymbolSequenceQueryHandler
{
    private const UNIT_PART_LENGTH = 3;

    /** The part of the symbol with the order of the group has two digits. */
    private const MAX_GROUP_INCREMENT = 99;

    public function __construct(private IGroupRepository $groups, private QueryBus $queryBus)
    {
    }

    public function __invoke(NextVariableSymbolSequenceQuery $query): ?VariableSymbol
    {
        $now = $query->getNow();
        $groups = $this->getGroupsCreatedInYear($query->getUnitId(), $now->format('Y'));
        $usedSymbols = array_map(
            static fn (Group $group): ?int => $group->getPaymentDefaults()->getNextVariableSymbol()?->toInt(),
            $groups,
        );
        $unitPart = $this->getLastDigitsOfUnitNumber($query->getUnitId());

        // After a group is removed, the number of groups leads to the series of another one, which is skipped.
        for ($increment = count($groups) + 1; $increment <= self::MAX_GROUP_INCREMENT; ++$increment) {
            $symbol = new VariableSymbol($now->format('y').$unitPart.Strings::padLeft((string) $increment, 2, '0').'001');

            if (! in_array($symbol->toInt(), $usedSymbols, true)) {
                return $symbol;
            }
        }

        return null;
    }

    /** @return Group[] */
    private function getGroupsCreatedInYear(int $unitId, string $year): array
    {
        return array_filter(
            $this->groups->findByUnits([$unitId], false),
            static fn (Group $group): bool => $group->getCreatedAt()?->format('Y') === $year,
        );
    }

    private function getLastDigitsOfUnitNumber(int $unitId): string
    {
        $unit = $this->queryBus->handle(new UnitQuery($unitId));

        if (! $unit instanceof Unit) {
            throw new LogicException('Assertion failed.');
        }
        $number = $unit->getShortRegistrationNumber();
        $number = ltrim($number, '0');
        $number = str_replace('-', '', $number);

        $length = Strings::length($number);

        if ($length > self::UNIT_PART_LENGTH) {
            return Strings::substring($number, $length - self::UNIT_PART_LENGTH);
        }

        return Strings::padLeft($number, self::UNIT_PART_LENGTH, '0');
    }
}
