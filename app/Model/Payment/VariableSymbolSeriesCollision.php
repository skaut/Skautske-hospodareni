<?php

declare(strict_types=1);

namespace App\Model\Payment;

/** Why a series of consecutive variable symbols cannot be used on a bank account, and the nearest one that can. */
final class VariableSymbolSeriesCollision
{
    /**
     * @param list<string>        $occupiedBy     what uses the taken symbols of the series, in the order of the symbols
     * @param VariableSymbol|null $suggestedFirst null when no free series is left
     */
    public function __construct(
        public readonly VariableSymbol $first,
        public readonly int $count,
        public readonly VariableSymbol $collidingSymbol,
        public readonly array $occupiedBy,
        public readonly ?VariableSymbol $suggestedFirst,
    ) {
    }
}
