<?php

declare(strict_types=1);

namespace App\Model\Common\Embeddable;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Entity\BankTransaction as PersistedBankTransaction;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Transaction as BankTransaction;
use App\Model\Utils\MoneyFactory;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Mockery as m;
use ReflectionClass;

final class TransactionTest extends Unit
{
    public function testStoredBankTransactionIsMappedToAllFields(): void
    {
        $date = new DateTimeImmutable('2026-03-14 11:00:00');
        $stored = new PersistedBankTransaction(
            m::mock(BankAccount::class),
            new BankTransaction(
                'fio:123',
                BankTransactionSource::FIO,
                $date,
                MoneyFactory::fromDecimal('200.50'),
                '2000942144/2010',
                'František Maša',
                123456,
                null,
                'note123',
                '123',
            ),
            $date,
        );

        $transaction = Transaction::fromBankTransaction($stored);

        self::assertSame('fio:123', $transaction->getId());
        self::assertSame('2000942144/2010', $transaction->getBankAccount());
        self::assertSame('František Maša', $transaction->getPayer());
        self::assertSame('note123', $transaction->getNote());
        self::assertSame('2026-03-14', $transaction->getDate()?->format('Y-m-d'));
    }

    public function testReflectionCreatedEmbeddableHasInitializedProperties(): void
    {
        $transaction = (new ReflectionClass(Transaction::class))->newInstanceWithoutConstructor();
        $reflection = new ReflectionClass($transaction);

        self::assertTrue($reflection->getProperty('id')->isInitialized($transaction));
        self::assertTrue($reflection->getProperty('bankAccount')->isInitialized($transaction));
        self::assertTrue($reflection->getProperty('payer')->isInitialized($transaction));
        self::assertTrue($reflection->getProperty('note')->isInitialized($transaction));
        self::assertTrue($reflection->getProperty('date')->isInitialized($transaction));
    }
}
