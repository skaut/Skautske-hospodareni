<?php

declare(strict_types=1);

namespace App\Model\Payment\Fio;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Exception\BankStatementUnavailable;
use App\Model\Bank\Exception\BankTimeLimit;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Exception\BankWrongTokenAccount;
use App\Model\Bank\Transaction;
use App\Model\Common\Embeddable\AccountNumber;
use App\Model\Utils\MoneyFactory;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Exception;
use Mockery as m;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use Nette\Caching\Storages\MemoryStorage;

use function array_keys;
use function array_map;

final class CachingClientDecoratorTest extends Unit
{
    public function testTransactionsExpireAfterFiveMinutes(): void
    {
        $dependencies = [];
        $storage = m::mock(Storage::class);
        $storage->shouldReceive('read')->once()->andReturnNull();
        $storage->shouldReceive('lock')->once();
        $storage->shouldReceive('write')
            ->once()
            ->withArgs(static function (string $key, mixed $data, array $given) use (&$dependencies): bool {
                $dependencies = $given;

                return true;
            });

        $this->load(new CachingClientDecorator($this->bank(1), new Cache($storage)), $this->account());

        // Only the expiration: tags would need a cache journal, which not every server has.
        self::assertSame([Cache::Expire], array_keys($dependencies));
        self::assertEqualsWithDelta(300, $dependencies[Cache::Expire], 2);
    }

    public function testNextRequestTakesTheSamePeriodFromTheCache(): void
    {
        $storage = new MemoryStorage();
        $bank = $this->bank(1);

        self::assertEquals(
            $this->load(new CachingClientDecorator($bank, new Cache($storage)), $this->account()),
            $this->load(new CachingClientDecorator($bank, new Cache($storage)), $this->account()),
        );
    }

    /** One page shows the overview of 60 days and pairs a shorter period, FIO would refuse the second request. */
    public function testShorterPeriodIsTakenFromTheListOfTheSameRequest(): void
    {
        $bank = m::mock(IFioClient::class);
        $bank->shouldReceive('getTransactions')->once()->andReturn([
            $this->transaction('after', '2026-12-12 00:00:00'),
            $this->transaction('last day', '2026-12-11 23:59:59'),
            $this->transaction('first day', '2026-12-10 00:00:00'),
            $this->transaction('before', '2026-12-09 23:59:59'),
        ]);
        $client = new CachingClientDecorator($bank, new Cache(new MemoryStorage()));

        $this->load($client, $this->account());
        $shorter = $client->getTransactions(new ChronosDate('2026-12-10'), new ChronosDate('2026-12-11'), $this->account());

        self::assertSame(['last day', 'first day'], array_map(static fn (Transaction $transaction): string => $transaction->getId(), $shorter));
    }

    /** Pairing of a longer period downloads also the overview, and the page may be opened again within 30 seconds. */
    public function testShorterPeriodOfADownloadedListIsReadyForTheNextRequest(): void
    {
        $storage = new MemoryStorage();
        $bank = $this->bank(1);
        $client = new CachingClientDecorator($bank, new Cache($storage));
        $client->getTransactions(new ChronosDate('2026-09-13'), new ChronosDate('2026-12-12'), $this->account());

        $overview = $this->load($client, $this->account());

        self::assertEquals($overview, $this->load(new CachingClientDecorator($bank, new Cache($storage)), $this->account()));
    }

    /** Storing it again would prolong its five minutes. */
    public function testShorterPeriodOfACachedListIsNotStored(): void
    {
        $storage = new MemoryStorage();
        $bank = $this->bank(2);
        $lastDay = new ChronosDate('2026-12-12');
        $this->load(new CachingClientDecorator($bank, new Cache($storage)), $this->account());

        $client = new CachingClientDecorator($bank, new Cache($storage));
        $this->load($client, $this->account());
        $client->getTransactions($lastDay, $lastDay, $this->account());

        (new CachingClientDecorator($bank, new Cache($storage)))->getTransactions($lastDay, $lastDay, $this->account());
    }

    public function testLongerPeriodIsDownloaded(): void
    {
        $client = new CachingClientDecorator($this->bank(2), new Cache(new MemoryStorage()));

        $this->load($client, $this->account());
        $client->getTransactions(new ChronosDate('2026-10-12'), new ChronosDate('2026-12-12'), $this->account());
    }

    public function testChangedAccountDoesNotGetTransactionsOfThePreviousOne(): void
    {
        $client = new CachingClientDecorator($this->bank(3), new Cache(new MemoryStorage()));

        $this->load($client, $this->account());
        $this->load($client, $this->account(token: 'new token'));
        $this->load($client, $this->account(number: '2000942152'));
    }

    /** @return array<string, array{Exception}> */
    public static function bankFailures(): array
    {
        return [
            'bank without a statement' => [new BankStatementUnavailable('FIO did not send the statement')],
            'bank error' => [new BankTimeout('There was an error when connecting to FIO')],
            'time limit' => [new BankTimeLimit('FIO allows only one request per 30 seconds')],
            'token of another account' => [new BankWrongTokenAccount('1/2010', '2/2010')],
        ];
    }

    /** @dataProvider bankFailures */
    public function testFailingBankIsAskedOnlyOnceInOneRequest(Exception $failure): void
    {
        $storage = new MemoryStorage();
        $failingBank = m::mock(IFioClient::class);
        $failingBank->shouldReceive('getTransactions')->once()->andThrow($failure);
        $client = new CachingClientDecorator($failingBank, new Cache($storage));

        // The overview, its reload and pairing of a shorter period.
        foreach (['2026-10-13', '2026-10-13', '2026-12-12'] as $since) {
            try {
                $client->getTransactions(new ChronosDate($since), new ChronosDate('2026-12-12'), $this->account());
                self::fail('The failure of the bank was hidden.');
            } catch (BankTimeLimit|BankTimeout|BankWrongTokenAccount $exception) {
                self::assertSame($failure, $exception);
            }
        }

        // The next request asks the bank again, a failure never gets into the cache.
        self::assertCount(1, $this->load(new CachingClientDecorator($this->bank(1), new Cache($storage)), $this->account()));
    }

    public function testFailureDoesNotHideTheListLoadedBefore(): void
    {
        $bank = m::mock(IFioClient::class);
        $bank->shouldReceive('getTransactions')->once()->andReturn([$this->transaction('key', '2026-12-12')]);
        $bank->shouldReceive('getTransactions')->once()->andThrow(new BankTimeLimit());
        $client = new CachingClientDecorator($bank, new Cache(new MemoryStorage()));

        $overview = $this->load($client, $this->account());
        try {
            $client->getTransactions(new ChronosDate('2026-09-01'), new ChronosDate('2026-12-12'), $this->account());
            self::fail('The failure of the bank was hidden.');
        } catch (BankTimeLimit) {
            self::assertEquals($overview, $this->load($client, $this->account()));
        }
    }

    /** Pairing of a longer period is refused, but the overview downloaded a minute ago is still good. */
    public function testFailureDoesNotHideTheListCachedByAnotherRequest(): void
    {
        $storage = new MemoryStorage();
        $overview = $this->load(new CachingClientDecorator($this->bank(1), new Cache($storage)), $this->account());

        $failingBank = m::mock(IFioClient::class);
        $failingBank->shouldReceive('getTransactions')->once()->andThrow(new BankTimeLimit());
        $client = new CachingClientDecorator($failingBank, new Cache($storage));

        try {
            $client->getTransactions(new ChronosDate('2026-09-01'), new ChronosDate('2026-12-12'), $this->account());
            self::fail('The failure of the bank was hidden.');
        } catch (BankTimeLimit) {
            self::assertEquals($overview, $this->load($client, $this->account()));
        }
    }

    private function bank(int $expectedRequests): IFioClient
    {
        $bank = m::mock(IFioClient::class);
        $bank->shouldReceive('getTransactions')->times($expectedRequests)->andReturn([$this->transaction('key', '2026-12-12')]);

        return $bank;
    }

    private function transaction(string $id, string $date): Transaction
    {
        return new Transaction(
            $id,
            BankTransactionSource::FIO,
            new DateTimeImmutable($date),
            MoneyFactory::fromDecimal('100'),
            '2000942144/2010',
            'Plátce',
            123,
            null,
            null,
            $id,
        );
    }

    private function account(string $token = 'token', string $number = '2000942144'): BankAccount
    {
        return m::mock(BankAccount::class, [
            'getId' => 10,
            'getToken' => $token,
            'getNumber' => new AccountNumber(null, $number, '2010'),
        ]);
    }

    /** @return Transaction[] */
    private function load(CachingClientDecorator $client, BankAccount $account): array
    {
        return $client->getTransactions(new ChronosDate('2026-10-13'), new ChronosDate('2026-12-12'), $account);
    }
}
