<?php

declare(strict_types=1);

namespace App\Components\Payment\BankAccountDetail;

use App\Model\Bank\Entity\BankTransaction;

final readonly class BankAccountTransactions
{
    /** @param list<BankTransaction>|null $transactions null when there is nothing to show, only a message */
    public function __construct(
        public ?array $transactions,
        public ?string $warningMessage = null,
        public ?string $errorMessage = null,
    ) {
    }
}
