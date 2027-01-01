<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Model\Payment\VariableSymbolSeriesCollision;

use function implode;
use function sprintf;

/** Texts about variable symbols taken on the bank account, the same wherever the symbols are generated. */
final class VariableSymbolMessages
{
    public const SERIES_TOO_LONG = 'Řada od tohoto VS by přesáhla 10 číslic. Zadejte nižší VS.';

    public static function occupied(VariableSymbolSeriesCollision $collision): string
    {
        $occupiedBy = implode(', ', $collision->occupiedBy);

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
}
