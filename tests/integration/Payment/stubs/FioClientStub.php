<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Transaction;
use App\Model\Payment\Fio\IFioClient;
use Cake\Chronos\ChronosDate;

class FioClientStub implements IFioClient
{
    /** @var Transaction[] */
    private array $transactions = [];

    /** @var list<ChronosDate> first days of the periods the bank was asked for */
    private array $askedSince = [];

    /** @param Transaction[] $transactions */
    public function setTransactions(array $transactions): void
    {
        $this->transactions = $transactions;
    }

    /** @return list<ChronosDate> */
    public function getAskedSince(): array
    {
        return $this->askedSince;
    }

    /** @return Transaction[] */
    public function getTransactions(ChronosDate $since, ChronosDate $until, BankAccount $account): array
    {
        $this->askedSince[] = $since;

        return $this->transactions;
    }
}
