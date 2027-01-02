<?php

declare(strict_types=1);

namespace App\Model\Payment\Fio;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Exception\BankStatementUnavailable;
use App\Model\Bank\Transaction;
use App\Model\Common\Embeddable\AccountNumber;
use App\Model\Utils\MoneyFactory;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Mockery as m;
use Nette\Caching\Cache;
use Nette\Caching\Storage;
use Nette\Caching\Storages\MemoryStorage;

use function array_keys;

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

    public function testBankIsAskedOnceForTheSamePeriod(): void
    {
        $client = new CachingClientDecorator($this->bank(1), new Cache(new MemoryStorage()));

        self::assertEquals($this->load($client, $this->account()), $this->load($client, $this->account()));
    }

    public function testChangedAccountDoesNotGetTransactionsOfThePreviousOne(): void
    {
        $client = new CachingClientDecorator($this->bank(3), new Cache(new MemoryStorage()));

        $this->load($client, $this->account());
        $this->load($client, $this->account(token: 'new token'));
        $this->load($client, $this->account(number: '2000942152'));
    }

    public function testFailingBankIsAskedOnlyOnceInOneRequest(): void
    {
        $storage = new MemoryStorage();
        $failure = new BankStatementUnavailable('FIO did not send the statement');
        $failingBank = m::mock(IFioClient::class);
        $failingBank->shouldReceive('getTransactions')->once()->andThrow($failure);
        $client = new CachingClientDecorator($failingBank, new Cache($storage));

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            try {
                $this->load($client, $this->account());
                self::fail('The failure of the bank was hidden.');
            } catch (BankStatementUnavailable $exception) {
                self::assertSame($failure, $exception);
            }
        }

        // The next request asks the bank again, a failure never gets into the cache.
        self::assertCount(1, $this->load(new CachingClientDecorator($this->bank(1), new Cache($storage)), $this->account()));
    }

    private function bank(int $expectedRequests): IFioClient
    {
        $bank = m::mock(IFioClient::class);
        $bank->shouldReceive('getTransactions')->times($expectedRequests)->andReturn([
            new Transaction(
                'key',
                BankTransactionSource::FIO,
                new DateTimeImmutable('2026-12-12'),
                MoneyFactory::fromDecimal('100'),
                '2000942144/2010',
                'Plátce',
                123,
                null,
                null,
                'key',
            ),
        ]);

        return $bank;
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
