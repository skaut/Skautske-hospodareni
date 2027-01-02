<?php

declare(strict_types=1);

namespace App\Model\Bank\IntegrationTests;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Entity\BankTransaction;
use App\Model\Bank\Entity\BankTransactionImportBatch;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Manager\BankTransactionImportManager;
use App\Model\Bank\Repository\BankTransactionImportBatchRepository;
use App\Model\Bank\Repository\BankTransactionRepository;
use App\Model\Bank\Services\BankTransactionKeyGenerator;
use App\Model\Bank\Services\BankTransactionService;
use App\Model\Bank\Services\GpcParser;
use App\Model\Bank\Transaction;
use App\Model\Infrastructure\Repositories\Payment\BankAccountRepository as LegacyBankAccountRepository;
use App\Model\Payment\Fio\IFioClient;
use App\Model\Payment\IUnitResolver;
use App\Model\Utils\MoneyFactory;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Helpers;
use IntegrationTest;
use InvalidArgumentException;
use Mockery as m;

final class BankTransactionServiceTest extends IntegrationTest
{
    private BankTransactionService $service;

    private LegacyBankAccountRepository $bankAccounts;

    private BankTransactionRepository $bankTransactions;

    private BankTransactionImportBatchRepository $importBatches;

    /** @return string[] */
    public function getTestedAggregateRoots(): array
    {
        return [
            BankAccount::class,
            BankTransaction::class,
            BankTransactionImportBatch::class,
        ];
    }

    protected function _before(): void
    {
        $this->tester->useConfigFiles(['config/doctrine.neon']);

        parent::_before();

        $this->bankAccounts = new LegacyBankAccountRepository($this->entityManager);
        $this->bankTransactions = new BankTransactionRepository($this->entityManager);
        $this->importBatches = new BankTransactionImportBatchRepository($this->entityManager);
        $this->service = new BankTransactionService(
            $this->bankAccounts,
            $this->bankTransactions,
            new BankTransactionImportManager($this->entityManager, $this->bankTransactions),
            m::mock(IFioClient::class),
            new GpcParser(),
            new BankTransactionKeyGenerator(),
        );
    }

    /**
     * Produkce má GPC transakce uložené pod klíčem z implementace nad ifm24/bank-statements, která
     * protiúčet nenormalizovala. Klíč je identifikátor napříč tabulkami, takže se nepřepisuje —
     * import místo toho musí transakci pod starým klíčem najít a znovu ji nezaložit.
     */
    public function testTransactionStoredUnderLegacyKeyIsNotImportedAgain(): void
    {
        $account = new BankAccount(
            1,
            'GPC účet',
            Helpers::createAccountNumber(),
            null,
            new DateTimeImmutable(),
            m::mock(IUnitResolver::class, ['getOfficialUnitId' => 1]),
            BankTransactionSource::GPC,
        );
        $this->bankAccounts->save($account);

        $contents = str_replace(
            '0000008310192897',
            '0000002000942144',
            (string) file_get_contents(__DIR__.'/../../../_data/bank/sample.gpc'),
        );

        $parsed = (new GpcParser())->parse(
            $account->getNumber()->getNumberWithPrefixAndBankCode(),
            $contents,
            new BankTransactionKeyGenerator(),
        )[0];

        $legacyKey = $parsed->getLegacyId();
        self::assertNotNull($legacyKey);
        self::assertNotSame($parsed->getId(), $legacyKey);

        // Řádek, jaký by v databázi zůstal po starém importu.
        $legacyTransaction = new Transaction(
            $legacyKey,
            BankTransactionSource::GPC,
            $parsed->getDate(),
            $parsed->getAmount(),
            '000000-0000000000/0000',
            $parsed->getName(),
            $parsed->getVariableSymbol(),
            $parsed->getConstantSymbol(),
            $parsed->getNote(),
            $parsed->getSourceTransactionId(),
        );
        $this->entityManager->persist(new BankTransaction($account, $legacyTransaction, new DateTimeImmutable()));
        $this->entityManager->flush();

        $batch = $this->service->importGpcTransactions($account->getId(), 'sample.gpc', $contents, 'Tester')->batch;

        self::assertSame(1, $batch->getTransactionCount());
        self::assertSame(0, $batch->getNewTransactionCount(), 'transakce pod starým klíčem se nesmí naimportovat znovu');

        $stored = $this->bankTransactions->findByAccountAndDateRange(
            $account,
            new DateTimeImmutable('2026-01-01 00:00:00'),
            new DateTimeImmutable('2026-12-31 23:59:59'),
        );
        self::assertCount(1, $stored);
        // Starý klíč zůstal nedotčený, protože na něj odkazují párování i doklady.
        self::assertSame($legacyKey, $stored[0]->getTransactionKey());
    }

    public function testRepeatedImportDoesNotCreateDuplicateTransactions(): void
    {
        $account = new BankAccount(
            1,
            'GPC účet',
            Helpers::createAccountNumber(),
            null,
            new DateTimeImmutable(),
            m::mock(IUnitResolver::class, ['getOfficialUnitId' => 1]),
            BankTransactionSource::GPC,
        );
        $this->bankAccounts->save($account);

        $contents = str_replace(
            '0000008310192897',
            '0000002000942144',
            (string) file_get_contents(__DIR__.'/../../../_data/bank/sample.gpc'),
        );
        self::assertNotSame('', $contents);
        $parsed = (new GpcParser())->parse(
            $account->getNumber()->getNumberWithPrefixAndBankCode(),
            $contents,
            new BankTransactionKeyGenerator(),
        );
        self::assertCount(1, $parsed);

        $firstImport = $this->service->importGpcTransactions($account->getId(), 'sample.gpc', $contents, 'Tester');
        $secondImport = $this->service->importGpcTransactions($account->getId(), 'sample.gpc', $contents, 'Tester');
        $firstBatch = $firstImport->batch;
        $secondBatch = $secondImport->batch;

        // A repeated import brings no new transaction, but the statement still covers the same days.
        self::assertSame($parsed[0]->getDate()->format('Y-m-d'), $firstImport->statementStart?->format('Y-m-d'));
        self::assertSame($parsed[0]->getDate()->format('Y-m-d'), $secondImport->statementStart?->format('Y-m-d'));

        self::assertSame(1, $firstBatch->getTransactionCount());
        self::assertSame(1, $firstBatch->getNewTransactionCount());
        self::assertSame(1, $secondBatch->getTransactionCount());
        self::assertSame(0, $secondBatch->getNewTransactionCount());
        self::assertTrue($this->service->hasTransactions($account));

        $transactions = $this->bankTransactions->findByAccountAndDateRange(
            $account,
            new DateTimeImmutable('2026-01-01 00:00:00'),
            new DateTimeImmutable('2026-12-31 23:59:59'),
        );
        self::assertCount(1, $transactions);
        self::assertSame(BankTransactionSource::GPC, $transactions[0]->getSource());

        $batches = $this->importBatches->findByBankAccount($account, 10);
        self::assertCount(2, $batches);
        self::assertSame([0, 1], array_map(
            static fn (BankTransactionImportBatch $batch): int => $batch->getNewTransactionCount(),
            $batches,
        ));
        self::assertSame([1, 1], array_map(
            static fn (BankTransactionImportBatch $batch): int => $batch->getTransactionCount(),
            $batches,
        ));
    }

    /**
     * Two people open the same account at once. Without the lock the second import would not see the transactions
     * of the first one and would end with a violation of the unique key.
     */
    public function testImportWaitsForAnotherImportOfTheSameAccount(): void
    {
        $account = new BankAccount(
            1,
            'FIO účet',
            Helpers::createAccountNumber(),
            'token',
            new DateTimeImmutable(),
            m::mock(IUnitResolver::class, ['getOfficialUnitId' => 1]),
            BankTransactionSource::FIO,
        );
        $this->bankAccounts->save($account);
        $transaction = new Transaction(
            'fio-1',
            BankTransactionSource::FIO,
            new DateTimeImmutable('2026-12-12'),
            MoneyFactory::fromDecimal('100'),
            '2000942144/2010',
            'Plátce',
            123,
            null,
            null,
            '1',
        );
        $importManager = new BankTransactionImportManager($this->entityManager, $this->bankTransactions);
        self::assertSame(1, $importManager->importFioTransactions($account, [$transaction], new DateTimeImmutable()));
        self::assertSame(0, $importManager->importFioTransactions($account, [$transaction], new DateTimeImmutable()));

        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $otherImport = DriverManager::getConnection($connection->getParams());
        $otherImport->beginTransaction();
        $otherImport->fetchOne('SELECT id FROM pa_bank_account WHERE id = ? FOR UPDATE', [$account->getId()]);

        try {
            // Nothing new to insert, so only the lock of the account can make it wait.
            $importManager->importFioTransactions($account, [$transaction], new DateTimeImmutable());
            self::fail('The import did not wait for the other one.');
        } catch (LockWaitTimeoutException) {
            self::assertTrue($otherImport->isTransactionActive());
        } finally {
            $otherImport->rollBack();
            $otherImport->close();
        }
    }

    public function testRejectsImportForDifferentBankAccountThanStatementHeader(): void
    {
        $account = new BankAccount(
            1,
            'Jiny GPC ucet',
            new \App\Model\Common\Embeddable\AccountNumber('19', '17608231', '0100'),
            null,
            new DateTimeImmutable(),
            m::mock(IUnitResolver::class, ['getOfficialUnitId' => 1]),
            BankTransactionSource::GPC,
        );
        $this->bankAccounts->save($account);

        $contents = (string) file_get_contents(__DIR__.'/../../../_data/bank/sample.gpc');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('GPC soubor patri k uctu 8310192897 a nelze jej importovat k uctu 19-17608231/0100.');

        $this->service->importGpcTransactions($account->getId(), 'sample.gpc', $contents, 'Tester');
    }
}
