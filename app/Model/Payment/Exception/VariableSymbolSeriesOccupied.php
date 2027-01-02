<?php

declare(strict_types=1);

namespace App\Model\Payment;

use Exception;

use function sprintf;

final class VariableSymbolSeriesOccupied extends Exception
{
    public function __construct(public readonly VariableSymbolSeriesCollision $collision)
    {
        parent::__construct(sprintf('Variable symbol %s of the generated series is already taken.', $collision->collidingSymbol));
    }
}
