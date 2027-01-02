<?php

declare(strict_types=1);

namespace App\Model\Bank\Exception;

/** The bank did not answer or answered without a statement, so unlike in other failures the token is not to blame. */
class BankStatementUnavailable extends BankTimeout
{
}
