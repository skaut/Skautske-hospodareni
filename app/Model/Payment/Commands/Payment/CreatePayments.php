<?php

declare(strict_types=1);

namespace App\Model\Payment\Commands\Payment;

use App\Model\Payment\Handlers\Payment\CreatePaymentsHandler;

/**
 * Adds several payments to a group, all of them or none.
 *
 * @see CreatePaymentsHandler
 */
final class CreatePayments
{
    /** @param list<CreatePayment> $payments all for the given group */
    public function __construct(private int $groupId, private array $payments)
    {
    }

    public function getGroupId(): int
    {
        return $this->groupId;
    }

    /** @return list<CreatePayment> */
    public function getPayments(): array
    {
        return $this->payments;
    }
}
