<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Common\Services\QueryBus;
use App\Model\Payment\Group;
use App\Model\Payment\PaymentService;
use App\Model\Payment\VariableSymbolSeriesCollision;
use App\Model\User\ReadModel\Queries\ActiveSkautisRoleQuery;
use App\Model\User\ReadModel\Queries\EditableUnitsQuery;

use function array_intersect;
use function array_keys;
use function array_map;
use function implode;
use function sprintf;

/** Texts about variable symbols taken on the bank account, the same wherever the symbols are generated. */
final class VariableSymbolMessages
{
    public const SERIES_TOO_LONG = 'Řada od tohoto VS by přesáhla 10 číslic. Zadejte nižší VS.';

    private const UNNAMED_GROUP = 'jiná platební nebo fakturační skupina v rámci stejného bankovního účtu';

    public function __construct(private PaymentService $payments, private QueryBus $queryBus)
    {
    }

    public function occupied(VariableSymbolSeriesCollision $collision): string
    {
        $occupiedBy = $this->occupiedBy($collision);

        if ($collision->count === 1) {
            $message = sprintf('VS %s je na stejném bankovním účtu už obsazený (%s).', $collision->collidingSymbol, $occupiedBy);

            return $collision->suggestedFirst === null
                ? $message
                : $message.sprintf(' Nejbližší volný VS je %s.', $collision->suggestedFirst);
        }

        $message = sprintf(
            'Od VS %s se všechny platby (celkem %d) do volného rozsahu nevejdou. První kolizní VS je %s (%s).',
            $collision->first,
            $collision->count,
            $collision->collidingSymbol,
            $occupiedBy,
        );

        return $collision->suggestedFirst === null
            ? $message
            : $message.sprintf(' Nejbližší volná řada začíná VS %s.', $collision->suggestedFirst);
    }

    /**
     * Names only the groups the user may open under the active role, by the same rule as the detail of a group
     * (see PaymentPresenter). The other groups and the invoices share one text without any name.
     */
    public function occupiedBy(VariableSymbolSeriesCollision $collision): string
    {
        $occupiedBy = [];
        $isUnnamedGroupUsed = $collision->usedByInvoice;
        $editableUnitIds = $collision->groupIds === [] ? [] : $this->editableUnitIds();

        foreach ($collision->groupIds as $groupId) {
            $group = $this->payments->getGroup($groupId);

            if ($group === null || array_intersect($group->getUnitIds(), $editableUnitIds) === []) {
                $isUnnamedGroupUsed = true;

                continue;
            }

            $occupiedBy[] = sprintf(
                $group->getState() === Group::STATE_OPEN ? 'skupina „%s“' : 'uzavřená skupina „%s“',
                $group->getName(),
            );
        }

        if ($isUnnamedGroupUsed) {
            $occupiedBy[] = self::UNNAMED_GROUP;
        }

        return implode(', ', $occupiedBy);
    }

    /** @return list<int> */
    private function editableUnitIds(): array
    {
        $role = $this->queryBus->handle(new ActiveSkautisRoleQuery());

        return array_map('\intval', array_keys($this->queryBus->handle(new EditableUnitsQuery($role))));
    }
}
