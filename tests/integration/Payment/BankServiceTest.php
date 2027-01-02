<?php

declare(strict_types=1);

namespace Tests\Integration\Pairing;

use App\Model\Bank\BankService;
use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Entity\BankTransaction;
use App\Model\Bank\Entity\BankTransactionPairing;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Transaction;
use App\Model\DTO\Payment\PairingResult;
use App\Model\Payment\FioClientStub;
use App\Model\Payment\Group;
use App\Model\Payment\Payment;
use App\Model\Payment\Repositories\IBankAccountRepository;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\VariableSymbol;
use App\Model\Utils\MoneyFactory;
use BankingFixtures;
use Cake\Chronos\ChronosDate;
use DateTimeImmutable;
use IntegrationTest;
use IntegrationTester;
use Nette\Utils\Random;

use function assert;
use function date;
use function reset;
use function sprintf;

class BankServiceTest extends IntegrationTest
{
    use BankingFixtures;

    /**
     * @var IntegrationTester
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.PropertyTypeHint.MissingNativeTypeHint
     */
    protected $tester;

    private BankService $bankService;

    private IPaymentRepository $payments;

    private IGroupRepository $groups;

    private IBankAccountRepository $bankAccounts;

    private int $nextTransactionId = 1;

    protected function _before(): void
    {
        $this->tester->useConfigFiles(['Payment/BankServiceTest.neon']);

        parent::_before();

        $this->bankService = $this->tester->grabService(BankService::class);
        $this->payments = $this->tester->grabService(IPaymentRepository::class);
        $this->groups = $this->tester->grabService(IGroupRepository::class);
        $this->bankAccounts = $this->tester->grabService(IBankAccountRepository::class);
    }

    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [
            BankAccount::class,
            BankTransaction::class,
            BankTransactionPairing::class,
            Group::class,
            Payment::class,
        ];
    }

    public function testPairGroups(): void
    {
        $I = $this->tester;

        $bankAccount = $this->createBankAccountFixture('Hlavní');

        $this->bankAccounts->save($bankAccount);

        $group1 = $this->addGroup($bankAccount); // ID: 1
        $group2 = $this->addGroup($bankAccount); // ID: 2

        $this->addPayment($group1, 200, '123');
        $this->addPayment($group1, 400, '345');
        $this->addPayment($group2, 400, '345');

        $I->grabService(FioClientStub::class)
            ->setTransactions([
                $this->createTransaction(200, '123'),
                $this->createTransaction(400, '345'),
                $this->createTransaction(500, ''),
            ]);

        $daysBack = 7;

        $pairingResults = $this->bankService->pairAllGroups([1], $daysBack);

        $pairingResult = reset($pairingResults);
        assert($pairingResult instanceof PairingResult);

        $dateSince = (new DateTimeImmutable(sprintf('- %d days', $daysBack)))->format('j.n.Y');
        $dateUntil = date('j.n.Y');
        $this->assertSame(1, $pairingResult->getCount());
        $this->assertSame($dateSince, $pairingResult->getSince()->format('j.n.Y'));
        $this->assertSame($dateUntil, $pairingResult->getUntil()->format('j.n.Y'));
        $this->assertSame(sprintf(
            'Platby na účtu "%s" byly spárovány (%d) za období %s - %s',
            $bankAccount->getName(),
            1,
            $dateSince,
            $dateUntil,
        ), $pairingResult->getMessage());
        self::assertSame([1], $this->activePairedPaymentIds());
    }

    public function testPairingOverMultipleGroupsUsesSameDomainCollisionRules(): void
    {
        $bankAccount = $this->createBankAccountFixture('Hlavní');
        $this->bankAccounts->save($bankAccount);

        $group1 = $this->addGroup($bankAccount);
        $group2 = $this->addGroup($bankAccount);

        $this->addPayment($group1, 200, '123');
        $this->addPayment($group1, 400, '345');
        $this->addPayment($group2, 400, '345');

        $this->tester->grabService(FioClientStub::class)
            ->setTransactions([
                $this->createTransaction(200, '123'),
                $this->createTransaction(400, '345'),
            ]);

        $pairingResults = $this->bankService->pairAllGroups([(int) $group1->getId(), (int) $group2->getId()], 7);

        self::assertCount(1, $pairingResults);
        self::assertSame([1], $this->activePairedPaymentIds());
    }

    /** @return array<string, array{int, int, int, int[]}> */
    public static function overviewsOnThePairingPage(): array
    {
        return [
            'no overview' => [7, 0, 7, [1]],
            'overview longer than the paired period' => [7, 60, 60, [1]],
            'overview shorter than the paired period' => [90, 60, 90, [1, 2]],
        ];
    }

    /**
     * FIO refuses the second request within 30 seconds, so the longer of both periods is downloaded at once.
     *
     * @param int[] $pairedPaymentIds
     *
     * @dataProvider overviewsOnThePairingPage
     */
    public function testBankIsAskedOnceForThePairedPeriodAndTheOverview(
        int $daysBack,
        int $overviewDaysBack,
        int $downloadedDaysBack,
        array $pairedPaymentIds,
    ): void {
        $bankAccount = $this->createBankAccountFixture('Hlavní');
        $this->bankAccounts->save($bankAccount);
        $group = $this->addGroup($bankAccount);
        $this->addPayment($group, 200, '123'); // ID: 1
        $this->addPayment($group, 400, '345'); // ID: 2

        $fio = $this->tester->grabService(FioClientStub::class);
        $fio->setTransactions([
            $this->createTransaction(200, '123'),
            new Transaction('old', BankTransactionSource::FIO, new DateTimeImmutable('- 30 days'), MoneyFactory::fromDecimal('400'), '', 'Payer', 345, null, '', 'old'),
        ]);

        $this->bankService->pairAllGroups([(int) $group->getId()], $daysBack, $overviewDaysBack);

        self::assertEquals([ChronosDate::today()->subDays($downloadedDaysBack)], $fio->getAskedSince());
        // The older transaction is downloaded for the overview only, the user did not choose to pair its day.
        self::assertSame($pairedPaymentIds, $this->activePairedPaymentIds());
    }

    public function testPairGroupsSkipsPaymentWithoutVariableSymbol(): void
    {
        $bankAccount = $this->createBankAccountFixture('Hlavní');
        $this->bankAccounts->save($bankAccount);

        $group = $this->addGroup($bankAccount);
        $this->addPayment($group, 200, null);

        $this->tester->grabService(FioClientStub::class)
            ->setTransactions([$this->createTransaction(200, '123')]);

        $pairingResults = $this->bankService->pairAllGroups([(int) $group->getId()], 7);

        // Nothing can be paired, so the account is skipped without asking the bank.
        self::assertSame([], $pairingResults);
        self::assertSame([], $this->activePairedPaymentIds());
    }

    public function testImportedStatementIsPairedWithOpenGroupsFromItsFirstDay(): void
    {
        $bankAccount = $this->createBankAccountFixture('GPC', null, BankTransactionSource::GPC);
        $this->bankAccounts->save($bankAccount);

        $openGroup = $this->addGroup($bankAccount);
        $closedGroup = $this->addGroup($bankAccount);
        $closedGroup->close('');
        $this->groups->save($closedGroup);

        $this->addPayment($openGroup, 200, '123'); // ID: 1
        $this->addPayment($openGroup, 300, '456'); // ID: 2
        $this->addPayment($closedGroup, 400, '789'); // ID: 3

        $this->storeTransaction($bankAccount, 200, '123', new DateTimeImmutable('- 20 days'));
        $this->storeTransaction($bankAccount, 300, '456', new DateTimeImmutable('- 40 days'));
        $this->storeTransaction($bankAccount, 400, '789', new DateTimeImmutable('- 20 days'));

        $pairingResults = $this->bankService->pairImportedStatement(
            $bankAccount->getId(),
            ChronosDate::today()->subDays(20),
            [(int) $openGroup->getId(), (int) $closedGroup->getId()],
        );

        self::assertCount(1, $pairingResults);
        self::assertSame(1, $pairingResults[0]->getCount());
        // The payment of the closed group and the transaction older than the statement stay unpaired.
        self::assertSame([1], $this->activePairedPaymentIds());
    }

    /** Pairing completes payments, so a statement imported on a shared account leaves groups the user may not edit. */
    public function testImportedStatementPairsOnlyGroupsTheUserMayEdit(): void
    {
        $bankAccount = $this->createBankAccountFixture('GPC', null, BankTransactionSource::GPC);
        $this->bankAccounts->save($bankAccount);

        $editableGroup = $this->addGroup($bankAccount);
        $otherGroup = $this->addGroup($bankAccount);

        $this->addPayment($editableGroup, 200, '123'); // ID: 1
        $this->addPayment($otherGroup, 300, '456'); // ID: 2

        $this->storeTransaction($bankAccount, 200, '123', new DateTimeImmutable('- 5 days'));
        $this->storeTransaction($bankAccount, 300, '456', new DateTimeImmutable('- 5 days'));

        $this->bankService->pairImportedStatement($bankAccount->getId(), ChronosDate::today()->subDays(10), [(int) $editableGroup->getId()]);

        self::assertSame([1], $this->activePairedPaymentIds());
    }

    private function addPayment(Group $group, float $amount, ?string $variableSymbol): void
    {
        $payment = new Payment(
            $group,
            Random::generate(),
            [],
            MoneyFactory::fromDecimal((string) $amount),
            new ChronosDate(),
            $variableSymbol === null ? null : new VariableSymbol($variableSymbol),
            null,
            null,
            '',
        );
        $this->payments->save($payment);
    }

    private function addGroup(?BankAccount $bankAccount): Group
    {
        $group = $this->createPaymentGroupFixture($bankAccount);
        $this->groups->save($group);

        return $group;
    }

    private function createTransaction(float $amount, ?string $variableSymbol): Transaction
    {
        return $this->createFioTransactionFixture($this->nextTransactionId++, $amount, $variableSymbol, '');
    }

    private function storeTransaction(BankAccount $bankAccount, float $amount, string $variableSymbol, DateTimeImmutable $date): void
    {
        $id = (string) $this->nextTransactionId++;

        $this->entityManager->persist(new BankTransaction(
            $bankAccount,
            new Transaction($id, BankTransactionSource::GPC, $date, MoneyFactory::fromDecimal((string) $amount), '', 'Payer', (int) $variableSymbol, null, '', $id),
            new DateTimeImmutable(),
        ));
        $this->entityManager->flush();
    }

    /** @return int[] */
    private function activePairedPaymentIds(): array
    {
        $pairings = $this->entityManager->getRepository(BankTransactionPairing::class)->findBy(['cancelledAt' => null]);

        return array_map(
            static fn (BankTransactionPairing $pairing): int => (int) $pairing->getPayment()?->getId(),
            $pairings,
        );
    }
}
