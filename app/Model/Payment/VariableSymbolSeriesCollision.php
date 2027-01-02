<?php

declare(strict_types=1);

namespace App\Model\Payment;

/**
 * Why a series of consecutive variable symbols cannot be used on a bank account, and the nearest one that can.
 *
 * It carries only the ids of the groups, as the current user may not be allowed to see their names
 * (see VariableSymbolMessages).
 */
final class VariableSymbolSeriesCollision
{
    /**
     * @param list<int>           $groupIds       payment groups using the taken symbols of the series, in the order of the symbols
     * @param bool                $usedByInvoice  some taken symbol of the series belongs to an invoice
     * @param VariableSymbol|null $suggestedFirst null when no free series is left
     */
    public function __construct(
        public readonly VariableSymbol $first,
        public readonly int $count,
        public readonly VariableSymbol $collidingSymbol,
        public readonly array $groupIds,
        public readonly bool $usedByInvoice,
        public readonly ?VariableSymbol $suggestedFirst,
    ) {
    }
}
