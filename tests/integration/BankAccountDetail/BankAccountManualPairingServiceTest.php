<?php

declare(strict_types=1);

namespace Tests\Integration\BankAccountDetail;

use App\Components\Grids\GridFactory;
use App\Components\Payment\BankAccountDetail\BankAccountDetailViewFactory;
use App\Components\Payment\BankAccountDetail\BankAccountManualPairingService;
use App\Model\Bank\BankTransactionPairingNotAllowed;
use App\Model\Bank\Entity\BankAccount;
use App\Model\Bank\Entity\BankTransaction;
use App\Model\Bank\Entity\BankTransactionPairing;
use App\Model\Bank\Enum\BankTransactionPairingMode;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Bank\Exception\BankStatementUnavailable;
use App\Model\Bank\Exception\BankTimeLimit;
use App\Model\Bank\Exception\BankTimeout;
use App\Model\Bank\Manager\BankTransactionPairingManager;
use App\Model\Bank\PairingCandidate;
use App\Model\Bank\Repository\BankTransactionPairingRepository;
use App\Model\Bank\Repository\BankTransactionRepository;
use App\Model\Bank\Services\AutomaticBankPairingService;
use App\Model\Bank\Services\BankPairingCandidateProvider;
use App\Model\Bank\Services\BankTransactionPairingService;
use App\Model\Bank\Transaction;
use App\Model\Infrastructure\Repositories\Payment\GroupRepository;
use App\Model\Infrastructure\Repositories\Payment\PaymentRepository;
use App\Model\Invoice\Embeddable\InvoiceCustomer;
use App\Model\Invoice\Embeddable\InvoiceSupplier;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Entity\InvoiceItem;
use App\Model\Invoice\Entity\InvoiceSequence;
use App\Model\Invoice\Enum\InvoicePaymentType;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\EmailTemplate;
use App\Model\Payment\EmailType;
use App\Model\Payment\Group;
use App\Model\Payment\IUnitResolver;
use App\Model\Payment\Payment;
use App\Model\Payment\VariableSymbol;
use App\Model\Utils\MoneyFactory;
use Brick\Math\BigDecimal;
use Cake\Chronos\ChronosDate;
use DateTimeImmutable;
use Exception;
use Helpers;
use Hskauting\Tests\NullEventBus;
use IntegrationTest;
use InvalidArgumentException;
use Mockery as m;
use Nette\Application\LinkGenerator;
use Nette\Application\Routers\SimpleRouter;
use Nette\Http\UrlScript;

final class BankAccountManualPairingServiceTest extends IntegrationTest
{
    private BankAccountManualPairingService $service;

    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [
            BankAccount::class,
            BankTransaction::class,
            BankTransactionPairing::class,
            Group::class,
            Payment::class,
            InvoiceSequence::class,
            Invoice::class,
            InvoiceItem::class,
        ];
    }

    protected function _before(): void
    {
        $this->tester->useConfigFiles(['config/doctrine.neon']);

        parent::_before();

        $pairingRepository = new BankTransactionPairingRepository($this->entityManager);
        $pairingManager = new BankTransactionPairingManager($this->entityManager, $pairingRepository);

        $this->service = new BankAccountManualPairingService(
            new BankTransactionRepository($this->entityManager),
            new PaymentRepository($this->entityManager, new NullEventBus()),
            new InvoiceRepository($this->entityManager),
            new BankTransactionPairingService(
                $this->entityManager,
                new AutomaticBankPairingService($pairingManager),
                $pairingManager,
                $pairingRepository,
                new GroupRepository($this->entityManager, new NullEventBus()),
            ),
        );
    }

    public function testSubunitCannotManuallyPairSiblingPaymentOrInvoice(): void
    {
        $bankAccount = $this->createBankAccount();
        $accessibleGroup = $this->createGroup(11, $bankAccount, 'Muj oddil');
        $siblingGroup = $this->createGroup(12, $bankAccount, 'Sourozenec');
        $siblingPayment = $this->createPayment($siblingGroup, 200.00, '200001');
        $siblingSequence = $this->createSequence(12, $bankAccount, 1);
        $siblingInvoice = $this->createInvoice($siblingSequence, $bankAccount, 'FA120001', '300001', '300.00');

        $paymentTransaction = $this->createTransaction($bankAccount, 200.00, 200001);
        $invoiceTransaction = $this->createTransaction($bankAccount, 300.00, 300001);

        try {
            $this->service->pairTransactionToPayment(
                $bankAccount->getId(),
                $paymentTransaction->getTransactionKey(),
                $siblingPayment->getId(),
                [(int) $accessibleGroup->getId()],
                'Tester',
            );
            self::fail('Sibling payment pairing should be blocked.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Platbu nelze v tomto scope bankovního účtu párovat.', $exception->getMessage());
        }

        try {
            $this->service->pairTransactionToInvoice(
                $bankAccount->getId(),
                $invoiceTransaction->getTransactionKey(),
                $siblingInvoice->getId(),
                [11],
                'Tester',
            );
            self::fail('Sibling invoice pairing should be blocked.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Faktura nebyla nalezena.', $exception->getMessage());
        }

        self::assertNull($this->entityManager->getRepository(BankTransactionPairing::class)->findOneBy([
            'transactionKey' => $paymentTransaction->getTransactionKey(),
        ]));
        self::assertNull($this->entityManager->getRepository(BankTransactionPairing::class)->findOneBy([
            'transactionKey' => $invoiceTransaction->getTransactionKey(),
        ]));
    }

    public function testManualPairingAllowsItemsWithinAccessibleScope(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Oddil');
        $payment = $this->createPayment($group, 200.00, '200001');
        $sequence = $this->createSequence(11, $bankAccount, 1);
        $invoice = $this->createInvoice($sequence, $bankAccount, 'FA110001', '300001', '300.00');

        $paymentTransaction = $this->createTransaction($bankAccount, 200.00, 200001);
        $invoiceTransaction = $this->createTransaction($bankAccount, 300.00, 300001);

        $paymentOutcome = $this->service->pairTransactionToPayment(
            $bankAccount->getId(),
            $paymentTransaction->getTransactionKey(),
            $payment->getId(),
            [(int) $group->getId()],
            'Tester',
        );
        self::assertSame('Bankovní transakce byla ručně spárována s platbou.', $paymentOutcome->successMessage);
        self::assertSame([], $paymentOutcome->warnings);

        $invoiceOutcome = $this->service->pairTransactionToInvoice(
            $bankAccount->getId(),
            $invoiceTransaction->getTransactionKey(),
            $invoice->getId(),
            [10, 11],
            'Tester',
        );
        self::assertSame('Bankovní transakce byla ručně spárována s fakturou.', $invoiceOutcome->successMessage);
        self::assertSame([], $invoiceOutcome->warnings);

        self::assertNotNull($payment->getTransaction());
        self::assertTrue($invoice->isPaid());
        self::assertNotNull($invoice->getTransaction());
    }

    public function testRepeatedManualPairingIsRejectedWithoutClosingEntityManager(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Oddil');
        $payment = $this->createPayment($group, 200.00, '200001');
        $transaction = $this->createTransaction($bankAccount, 200.00, 200001);
        $pair = fn () => $this->service->pairTransactionToPayment(
            $bankAccount->getId(),
            $transaction->getTransactionKey(),
            $payment->getId(),
            [(int) $group->getId()],
            'Tester',
        );

        $pair();

        try {
            $pair();
            self::fail('Repeated pairing of the same transaction should be rejected.');
        } catch (BankTransactionPairingNotAllowed $exception) {
            self::assertSame('Bankovní transakce už je spárovaná.', $exception->getMessage());
        }

        self::assertTrue($this->entityManager->isOpen());
        self::assertCount(1, $this->entityManager->getRepository(BankTransactionPairing::class)->findBy([
            'transactionKey' => $transaction->getTransactionKey(),
        ]));
    }

    public function testDetailDoesNotOfferManualCandidatesForPairedTransactionAndAllowsNoVariableSymbolByAmount(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Oddil');
        $amountCandidate = $this->createPayment($group, 150.00, '150001');
        $pairedPayment = $this->createPayment($group, 200.00, '200001');
        $withoutVariableSymbol = $this->createTransaction($bankAccount, 150.00, null);
        $pairedTransaction = $this->createTransaction($bankAccount, 200.00, 200001);
        $activePairing = BankTransactionPairing::forPayment(
            $pairedTransaction,
            $pairedTransaction->getTransactionKey(),
            $pairedPayment,
            BankTransactionPairingMode::MANUAL,
            new DateTimeImmutable('2026-03-14 12:00:00'),
            'Tester',
            $bankAccount->getId(),
            $bankAccount->getName(),
            (string) $bankAccount->getNumber(),
            $bankAccount->getNumber()->getBankCode(),
        );

        $accounts = m::mock(BankAccountService::class);
        $accounts->shouldReceive('getPersistentTransactions')
            ->once()
            ->with($bankAccount->getId(), 60)
            ->andReturn([$withoutVariableSymbol, $pairedTransaction]);
        $accounts->shouldReceive('getImportBatches')
            ->once()
            ->with($bankAccount->getId())
            ->andReturn([]);

        $pairingCandidates = m::mock(BankPairingCandidateProvider::class);
        $pairingCandidates->shouldReceive('getDomainCandidatesForBankAccount')
            ->once()
            ->with($bankAccount->getId())
            ->andReturn([]);

        $pairings = m::mock(BankTransactionPairingRepository::class);
        $pairings->shouldReceive('findActiveByTransactionKeys')
            ->once()
            ->with([$withoutVariableSymbol->getTransactionKey(), $pairedTransaction->getTransactionKey()])
            ->andReturn([$activePairing]);

        $factory = new BankAccountDetailViewFactory(
            $accounts,
            $pairingCandidates,
            $pairings,
            new PaymentRepository($this->entityManager, new NullEventBus()),
            new InvoiceRepository($this->entityManager),
            new GroupRepository($this->entityManager, new NullEventBus()),
            new LinkGenerator(new SimpleRouter(), new UrlScript('https://example.test/')),
            new GridFactory(),
        );

        $detail = $factory->create($bankAccount->getId(), [(int) $group->getId() => $group->getName()], [11], includeInvoices: false);

        self::assertNotNull($detail->transactionRows);
        self::assertSame('payment:'.$amountCandidate->getId(), $detail->transactionRows[0]->manualCandidates[0]->targetKey);
        self::assertNull($detail->transactionRows[0]->conflictReason);
        self::assertSame([], $detail->transactionRows[1]->manualCandidates);
        self::assertNotNull($detail->transactionRows[1]->pairing);
    }

    public function testPaymentGroupDetailOnlyOffersItsOwnPaymentsAndWarnsAboutOtherGroups(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Moje skupina');
        $otherGroup = $this->createGroup(11, $bankAccount, 'Jiná skupina');
        $payment = $this->createPayment($group, 200.00, '200001');
        $otherPayment = $this->createPayment($otherGroup, 200.00, '200001');
        $transaction = $this->createTransaction($bankAccount, 200.00, 200001);

        $accounts = m::mock(BankAccountService::class);
        $accounts->shouldReceive('getPersistentTransactions')
            ->once()
            ->with($bankAccount->getId(), 60)
            ->andReturn([$transaction]);

        $pairingCandidates = m::mock(BankPairingCandidateProvider::class);
        $pairingCandidates->shouldReceive('getDomainCandidatesForBankAccount')
            ->once()
            ->with($bankAccount->getId())
            ->andReturn([PairingCandidate::forPayment($payment), PairingCandidate::forPayment($otherPayment)]);

        $pairings = m::mock(BankTransactionPairingRepository::class);
        $pairings->shouldReceive('findActiveByTransactionKeys')
            ->once()
            ->with([$transaction->getTransactionKey()])
            ->andReturn([]);

        $factory = new BankAccountDetailViewFactory(
            $accounts,
            $pairingCandidates,
            $pairings,
            new PaymentRepository($this->entityManager, new NullEventBus()),
            new InvoiceRepository($this->entityManager),
            new GroupRepository($this->entityManager, new NullEventBus()),
            new LinkGenerator(new SimpleRouter(), new UrlScript('https://example.test/')),
            new GridFactory(),
        );

        $groupId = $group->getId();
        if ($groupId === null) {
            self::fail('Expected persisted payment group to have an ID.');
        }

        $detail = $factory->createForPaymentGroup($bankAccount->getId(), $groupId, $group->getName(), $payment->getId());

        self::assertNotNull($detail->transactionRows);
        self::assertSame(
            'Zobrazené transakce relevantní pro platbu '.$payment->getName().'.',
            $detail->focusTargetLabel,
        );
        self::assertCount(1, $detail->transactionRows[0]->manualCandidates);
        self::assertSame('payment:'.$payment->getId(), $detail->transactionRows[0]->manualCandidates[0]->targetKey);
        self::assertCount(1, $detail->transactionRows[0]->exactCandidates);
        self::assertSame('payment:'.$payment->getId(), $detail->transactionRows[0]->exactCandidates[0]->targetKey);
        self::assertSame(
            'Nespárovaná platba odpovídá více platebním skupinám se stejným VS a částkou.',
            $detail->transactionRows[0]->conflictReason,
        );
    }

    /** @return array<string, array{Exception, string, bool}> */
    public static function bankFailures(): array
    {
        return [
            'bank without a statement' => [
                new BankStatementUnavailable(),
                'Fio banka teď neposlala výpis z účtu. Zkuste to prosím za chvíli znovu.',
                true,
            ],
            'bank error' => [
                new BankTimeout(),
                'Nepodařilo se připojit k bankovnímu serveru. Zkontrolujte svůj API token pro přístup k účtu.',
                true,
            ],
            'time limit' => [
                new BankTimeLimit(),
                'Mezi dotazy na bankovnictví musí být prodleva 1 minuta!',
                false,
            ],
        ];
    }

    /** @dataProvider bankFailures */
    public function testStoredTransactionsAreShownWhenTheBankFails(Exception $failure, string $message): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Oddil');
        $payment = $this->createPayment($group, 150.00, '150001');
        $transaction = $this->createTransaction($bankAccount, 150.00, null);
        $factory = $this->createDetailFactoryWithFailingBank($bankAccount, $failure, [$transaction]);

        $accountDetail = $factory->create($bankAccount->getId(), [(int) $group->getId() => $group->getName()], [11], includeInvoices: false);
        $groupDetail = $factory->createForPaymentGroup($bankAccount->getId(), (int) $group->getId(), $group->getName());

        foreach ([$accountDetail, $groupDetail] as $detail) {
            self::assertNotNull($detail->transactionRows);
            self::assertCount(1, $detail->transactionRows);
            // The work goes on: a stored transaction can still be paired.
            self::assertSame('payment:'.$payment->getId(), $detail->transactionRows[0]->manualCandidates[0]->targetKey);
            self::assertSame($message.' Zobrazujeme dříve stažené transakce, ty nejnovější mohou chybět.', $detail->warningMessage);
            self::assertNull($detail->errorMessage);
        }
    }

    /** @dataProvider bankFailures */
    public function testOnlyTheReasonIsShownWhenTheBankFailsAndNothingIsStored(Exception $failure, string $message, bool $isError): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup(11, $bankAccount, 'Oddil');
        $factory = $this->createDetailFactoryWithFailingBank($bankAccount, $failure, []);

        $accountDetail = $factory->create($bankAccount->getId(), [(int) $group->getId() => $group->getName()], [11], includeInvoices: false);
        $groupDetail = $factory->createForPaymentGroup($bankAccount->getId(), (int) $group->getId(), $group->getName());

        foreach ([$accountDetail, $groupDetail] as $detail) {
            self::assertNull($detail->transactionRows);
            self::assertSame($isError ? $message : null, $detail->errorMessage);
            self::assertSame($isError ? null : $message, $detail->warningMessage);
        }
    }

    /** @param list<BankTransaction> $storedTransactions */
    private function createDetailFactoryWithFailingBank(BankAccount $bankAccount, Exception $failure, array $storedTransactions): BankAccountDetailViewFactory
    {
        $accounts = m::mock(BankAccountService::class);
        $accounts->shouldReceive('getPersistentTransactions')->twice()->with($bankAccount->getId(), 60)->andThrow($failure);
        $accounts->shouldReceive('getStoredTransactions')->twice()->with($bankAccount->getId(), 60)->andReturn($storedTransactions);
        $accounts->allows('getImportBatches')->andReturn([]);

        return new BankAccountDetailViewFactory(
            $accounts,
            m::mock(BankPairingCandidateProvider::class, ['getDomainCandidatesForBankAccount' => []]),
            m::mock(BankTransactionPairingRepository::class, ['findActiveByTransactionKeys' => []]),
            new PaymentRepository($this->entityManager, new NullEventBus()),
            new InvoiceRepository($this->entityManager),
            new GroupRepository($this->entityManager, new NullEventBus()),
            new LinkGenerator(new SimpleRouter(), new UrlScript('https://example.test/')),
            new GridFactory(),
        );
    }

    private function createBankAccount(): BankAccount
    {
        $account = new BankAccount(
            10,
            'Strediskovy ucet',
            Helpers::createAccountNumber(),
            'token',
            new DateTimeImmutable('2026-03-14 08:00:00'),
            m::mock(IUnitResolver::class, ['getOfficialUnitId' => 10]),
        );
        $account->allowForSubunits();
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function createGroup(int $unitId, BankAccount $bankAccount, string $name): Group
    {
        $group = new Group(
            [$unitId],
            null,
            $name,
            new Group\PaymentDefaults(null, null, null, null),
            new DateTimeImmutable('2026-03-14 09:00:00'),
            [EmailType::PAYMENT_INFO => new EmailTemplate('', '')],
            null,
            $bankAccount,
            new \Stubs\BankAccountAccessCheckerStub(),
            new \Stubs\OAuthsAccessCheckerStub(),
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        return $group;
    }

    private function createPayment(Group $group, float $amount, string $variableSymbol): Payment
    {
        $payment = new Payment(
            $group,
            'Platba '.$variableSymbol,
            [],
            MoneyFactory::fromDecimal((string) $amount),
            new ChronosDate('2026-03-20'),
            new VariableSymbol($variableSymbol),
            null,
            null,
            '',
        );
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        return $payment;
    }

    private function createSequence(int $unitId, BankAccount $bankAccount, int $sequenceId): InvoiceSequence
    {
        $sequence = new InvoiceSequence($unitId, 'FA', 2026, 'Faktury', $bankAccount, null, 14, '00001');
        $sequence->setSequenceId($sequenceId);
        $this->entityManager->persist($sequence);
        $this->entityManager->flush();

        return $sequence;
    }

    private function createInvoice(
        InvoiceSequence $sequence,
        BankAccount $bankAccount,
        string $invoiceNumber,
        string $variableSymbol,
        string $amount,
    ): Invoice {
        $invoice = new Invoice(
            $sequence,
            new InvoiceSupplier(10, 'Dodavatel', 'Ulice', 'Praha', '11000', '12345678'),
            new InvoiceCustomer('Odběratel', 'Ulice', 'Brno', '60200', '1', '', ''),
            'Tester',
            new DateTimeImmutable('2026-03-20'),
            new DateTimeImmutable('2026-03-10'),
            new DateTimeImmutable('2026-03-10'),
            InvoicePaymentType::TRANSFER,
            $bankAccount->getNumber(),
            null,
            null,
            $bankAccount->getName(),
        );
        $invoice->addItem(new InvoiceItem(BigDecimal::of($amount), 'Položka'));
        $invoice->assignNumbering((int) $variableSymbol, $invoiceNumber, new VariableSymbol($variableSymbol));
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();

        return $invoice;
    }

    private function createTransaction(BankAccount $bankAccount, float $amount, ?int $variableSymbol): BankTransaction
    {
        $transaction = new BankTransaction(
            $bankAccount,
            new Transaction(
                'tx-'.$variableSymbol.'-'.(string) $amount,
                BankTransactionSource::FIO,
                new DateTimeImmutable('2026-03-14 10:00:00'),
                MoneyFactory::fromDecimal((string) $amount),
                '12-3456789/2010',
                'Frantisek Masa',
                $variableSymbol,
                null,
                'Poznamka',
                'src-'.$variableSymbol.'-'.(string) $amount,
            ),
            new DateTimeImmutable('2026-03-14 10:05:00'),
        );
        $this->entityManager->persist($transaction);
        $this->entityManager->flush();

        return $transaction;
    }
}
