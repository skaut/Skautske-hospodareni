<?php

declare(strict_types=1);

namespace App\Model\Payment\Services;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Entity\InvoiceSequence;
use App\Model\Invoice\Enum\InvoicePaymentType;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Payment\Group;
use App\Model\Payment\InvalidVariableSymbol;
use App\Model\Payment\Payment;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\VariableSymbol;
use App\Model\Payment\VariableSymbolCollision;
use App\Model\Payment\VariableSymbolSeriesCollision;

use function array_filter;
use function array_key_first;
use function array_keys;
use function array_unique;
use function array_values;
use function in_array;
use function ksort;
use function sort;

use const ARRAY_FILTER_USE_KEY;

final class VariableSymbolCollisionChecker
{
    public function __construct(
        private IPaymentRepository $payments,
        private InvoiceRepository $invoices,
    ) {
    }

    public function assertUniqueForInvoice(Invoice $invoice, VariableSymbol $variableSymbol): void
    {
        if ($invoice->getPaymentType() !== InvoicePaymentType::TRANSFER) {
            return;
        }

        $bankAccount = $invoice->getBankAccount();

        if ($bankAccount === null) {
            return;
        }

        if ($this->hasCollision($bankAccount->getId(), $variableSymbol, null, $invoice->hasId() ? $invoice->getId() : null)) {
            throw VariableSymbolCollision::forBankAccount($variableSymbol);
        }
    }

    public function assertUniqueForPayment(Group $group, ?int $excludePaymentId, VariableSymbol $variableSymbol): void
    {
        $bankAccountId = $group->getBankAccountId();

        if ($bankAccountId === null) {
            return;
        }

        if ($this->hasCollision($bankAccountId, $variableSymbol, $excludePaymentId)) {
            throw VariableSymbolCollision::forBankAccount($variableSymbol);
        }
    }

    /**
     * Checks the variable symbols of payments about to be added to the group, all before any of them is added:
     * the same as one new payment, and none may repeat among them, as the later one would collide with the first.
     *
     * @param  array<array-key, VariableSymbol>          $variableSymbols
     * @return array<array-key, VariableSymbolCollision> by the key of the colliding symbol
     */
    public function findCollisionsOfNewPayments(Group $group, array $variableSymbols): array
    {
        if ($group->getBankAccountId() === null) {
            return [];
        }

        $collisions = [];
        $seen = [];

        foreach ($variableSymbols as $key => $variableSymbol) {
            if (isset($seen[(string) $variableSymbol])) {
                $collisions[$key] = VariableSymbolCollision::repeatedAmongNewPayments($variableSymbol);

                continue;
            }

            $seen[(string) $variableSymbol] = true;

            try {
                $this->assertUniqueForPayment($group, null, $variableSymbol);
            } catch (VariableSymbolCollision $collision) {
                $collisions[$key] = $collision;
            }
        }

        return $collisions;
    }

    /**
     * Checks that the whole series of consecutive variable symbols is free on the bank account before any of them
     * is used. Only open payments and invoices take a symbol; the suggested series avoids the paid payments too,
     * so it does not start in a gap inside the series of another group.
     *
     * @throws InvalidVariableSymbol the series does not fit in the digits of a variable symbol
     */
    public function findSeriesCollision(?int $bankAccountId, VariableSymbol $first, int $count): ?VariableSymbolSeriesCollision
    {
        if ($count < 1) {
            return null;
        }

        $last = $first->increment($count - 1);

        if ($bankAccountId === null) {
            return null;
        }

        $usedNumbers = [];
        /** @var array<int, int|null> $takenBy the payment group by the taken symbol, null for an invoice */
        $takenBy = [];

        foreach ($this->payments->findUsedVariableSymbols($bankAccountId, $first) as $used) {
            $usedNumbers[$used['number']] = true;

            if ($used['isOpen']) {
                $takenBy[$used['number']] ??= $used['groupId'];
            }
        }

        foreach ($this->invoices->findOpenTransferInvoicesForBankAccount($bankAccountId) as $invoice) {
            $number = $invoice->getVariableSymbol()->toInt();

            if ($number >= $first->toInt()) {
                $usedNumbers[$number] = true;
                $takenBy[$number] ??= null;
            }
        }

        ksort($takenBy);
        $takenInSeries = array_filter($takenBy, static fn (int $number): bool => $number <= $last->toInt(), ARRAY_FILTER_USE_KEY);

        if ($takenInSeries === []) {
            return null;
        }

        return new VariableSymbolSeriesCollision(
            $first,
            $count,
            new VariableSymbol((string) array_key_first($takenInSeries)),
            array_values(array_unique(array_filter($takenInSeries, static fn (?int $groupId): bool => $groupId !== null))),
            in_array(null, $takenInSeries, true),
            $this->findFreeSeries(array_keys($usedNumbers), $first, $count),
        );
    }

    public function assertGroupCanUseBankAccount(Group $group, ?BankAccount $bankAccount): void
    {
        if ($bankAccount === null) {
            return;
        }

        foreach ($this->payments->findByGroup((int) $group->getId()) as $payment) {
            if (! $payment instanceof Payment || ! $payment->canBePaired()) {
                continue;
            }

            $variableSymbol = $payment->getVariableSymbol();

            if ($variableSymbol === null) {
                continue;
            }

            if ($this->hasCollision($bankAccount->getId(), $variableSymbol, $payment->getId())) {
                throw VariableSymbolCollision::forBankAccount($variableSymbol);
            }
        }
    }

    public function assertSequenceCanUseBankAccount(InvoiceSequence $sequence, ?BankAccount $bankAccount): void
    {
        if ($bankAccount === null) {
            return;
        }

        foreach ($this->invoices->findOpenTransferInvoicesInSequence($sequence) as $invoice) {
            $variableSymbol = $invoice->getVariableSymbol();

            if ($this->hasCollision($bankAccount->getId(), $variableSymbol, null, $invoice->getId())) {
                throw VariableSymbolCollision::forBankAccount($variableSymbol);
            }
        }
    }

    /** @param list<int> $usedNumbers none of them lower than $from */
    private function findFreeSeries(array $usedNumbers, VariableSymbol $from, int $count): ?VariableSymbol
    {
        sort($usedNumbers);
        $first = $from->toInt();

        foreach ($usedNumbers as $number) {
            if ($number >= $first + $count) {
                break;
            }

            $first = $number + 1;
        }

        try {
            $suggested = new VariableSymbol((string) $first);
            $suggested->increment($count - 1);

            return $suggested;
        } catch (InvalidVariableSymbol) {
            return null;
        }
    }

    private function hasCollision(
        int $bankAccountId,
        VariableSymbol $variableSymbol,
        ?int $excludePaymentId = null,
        ?int $excludeInvoiceId = null,
    ): bool {
        return $this->payments->existsOpenPaymentWithVariableSymbolForBankAccount($bankAccountId, $variableSymbol, $excludePaymentId)
            || $this->invoices->existsOpenTransferInvoiceWithVariableSymbolForBankAccount($bankAccountId, $variableSymbol, $excludeInvoiceId);
    }
}
