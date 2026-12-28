<?php

declare(strict_types=1);

namespace App\Components\Payment;

use Cake\Chronos\ChronosDate;
use Money\Money;

/** A person offered for adding to a payment group, with the values prefilled in the form. */
final class MassAddPerson
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?int $unitId = null,
        public readonly string $unitName = '',
        public readonly ?Money $amount = null,
        public readonly string $note = '',
        public readonly string $variableSymbol = '',
        public readonly ?ChronosDate $dueDate = null,
    ) {
    }
}
