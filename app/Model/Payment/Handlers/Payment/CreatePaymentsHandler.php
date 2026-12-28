<?php

declare(strict_types=1);

namespace App\Model\Payment\Handlers\Payment;

use App\Model\Payment\Commands\Payment\CreatePayments;
use App\Model\Payment\Payment;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\Services\VariableSymbolCollisionChecker;
use InvalidArgumentException;

use function reset;

final class CreatePaymentsHandler
{
    public function __construct(
        private IPaymentRepository $payments,
        private IGroupRepository $groups,
        private VariableSymbolCollisionChecker $variableSymbolCollisionChecker,
    ) {
    }

    /** Everything that can refuse a payment comes before the first one is saved. */
    public function __invoke(CreatePayments $command): void
    {
        $group = $this->groups->find($command->getGroupId());
        $payments = [];
        $variableSymbols = [];

        foreach ($command->getPayments() as $payment) {
            if ($payment->getGroupId() !== $command->getGroupId()) {
                throw new InvalidArgumentException('All payments must belong to the same group.');
            }

            if ($payment->getVariableSymbol() !== null) {
                $variableSymbols[] = $payment->getVariableSymbol();
            }

            $payments[] = new Payment(
                $group,
                $payment->getName(),
                $payment->getRecipients(),
                $payment->getAmount(),
                $payment->getDueDate(),
                $payment->getVariableSymbol(),
                $payment->getConstantSymbol(),
                $payment->getPersonId(),
                $payment->getNote(),
            );
        }

        $collisions = $this->variableSymbolCollisionChecker->findCollisionsOfNewPayments($group, $variableSymbols);

        if ($collisions !== []) {
            throw reset($collisions);
        }

        $this->payments->saveMany($payments);
    }
}
