<?php

declare(strict_types=1);

namespace App\Model\Payment\Services;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Infrastructure\Repositories\Payment\PaymentRepository;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Entity\InvoiceItem;
use App\Model\Invoice\Entity\InvoiceSequence;
use App\Model\Invoice\Enum\InvoicePaymentType;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Payment\EmailTemplate;
use App\Model\Payment\EmailType;
use App\Model\Payment\Group;
use App\Model\Payment\InvalidVariableSymbol;
use App\Model\Payment\Payment;
use App\Model\Payment\VariableSymbol;
use App\Model\Payment\VariableSymbolCollision;
use App\Model\Utils\MoneyFactory;
use BankingFixtures;
use DateTimeImmutable;
use Hskauting\Tests\NullEventBus;
use IntegrationTest;
use Stubs\BankAccountAccessCheckerStub;
use Stubs\OAuthsAccessCheckerStub;

use function array_keys;

final class VariableSymbolCollisionCheckerTest extends IntegrationTest
{
    use BankingFixtures;

    private VariableSymbolCollisionChecker $checker;

    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [
            BankAccount::class,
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

        $this->checker = new VariableSymbolCollisionChecker(
            new PaymentRepository($this->entityManager, new NullEventBus()),
            new InvoiceRepository($this->entityManager),
        );
    }

    public function testInvoiceVariableSymbolCollidesWithOpenPaymentOnSameAccount(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup($bankAccount);
        $this->createPayment($group, '123456');

        $sequence = $this->createSequence($bankAccount, 1);
        $invoice = $this->createInvoice($sequence, $bankAccount, 'FA123456', '123456');

        $this->expectException(VariableSymbolCollision::class);
        $this->expectExceptionMessage(
            'Variabilní symbol 123456 je už použitý u jiné otevřené bankovní platby nebo faktury na stejném účtu.',
        );

        $this->checker->assertUniqueForInvoice($invoice, new VariableSymbol('123456'));
    }

    public function testPaymentVariableSymbolCollidesWithOpenInvoiceOnSameAccount(): void
    {
        $bankAccount = $this->createBankAccount();
        $sequence = $this->createSequence($bankAccount, 1);
        $this->persistInvoice($this->createInvoice($sequence, $bankAccount, 'FA123456', '123456'));

        $group = $this->createGroup($bankAccount);

        $this->expectException(VariableSymbolCollision::class);
        $this->expectExceptionMessage(
            'Variabilní symbol 123456 je už použitý u jiné otevřené bankovní platby nebo faktury na stejném účtu.',
        );

        $this->checker->assertUniqueForPayment($group, null, new VariableSymbol('123456'));
    }

    /** Payments added at once are checked all before the first is added, also against each other. */
    public function testNewPaymentsCollideWithOpenPaymentAndWithEachOther(): void
    {
        $bankAccount = $this->createBankAccount();
        $this->createPayment($this->createGroup($bankAccount), '997007');
        $group = $this->createGroup($bankAccount);

        $collisions = $this->checker->findCollisionsOfNewPayments($group, [
            'first' => new VariableSymbol('997001'),
            'taken' => new VariableSymbol('997007'),
            'second' => new VariableSymbol('997002'),
            'repeated' => new VariableSymbol('997001'),
        ]);

        self::assertSame(['taken', 'repeated'], array_keys($collisions));
        self::assertSame(
            'Variabilní symbol 997007 je už použitý u jiné otevřené bankovní platby nebo faktury na stejném účtu.',
            $collisions['taken']->getMessage(),
        );
        self::assertSame('Variabilní symbol 997001 je zadaný u více přidávaných plateb.', $collisions['repeated']->getMessage());
    }

    public function testFreeSeriesHasNoCollision(): void
    {
        $bankAccount = $this->createBankAccount();
        $this->createPayment($this->createGroup($bankAccount), '991045');

        self::assertNull($this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991042'), 3));
        self::assertNull($this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991046'), 3));
        self::assertNull($this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991045'), 0));
        self::assertNull($this->checker->findSeriesCollision(null, new VariableSymbol('991045'), 3));

        $otherAccount = $this->createBankAccount();
        self::assertNull($this->checker->findSeriesCollision($otherAccount->getId(), new VariableSymbol('991045'), 3));
    }

    public function testCollisionGivesFirstTakenSymbolItsUsersAndNearestFreeSeries(): void
    {
        $bankAccount = $this->createBankAccount();
        $camp = $this->createGroup($bankAccount, 'Tábor');
        $this->createPayment($camp, '991046');
        $this->createPayment($camp, '991045');
        $closed = $this->createGroup($bankAccount, 'Výprava');
        $this->createPayment($closed, '991047');
        $closed->close('');
        $this->entityManager->flush();
        $sequence = $this->createSequence($bankAccount, 1);
        $this->persistInvoice($this->createInvoice($sequence, $bankAccount, 'FA991050', '991050'));

        $collision = $this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991044'), 4);

        self::assertNotNull($collision);
        self::assertSame('991045', (string) $collision->collidingSymbol);
        self::assertSame([$camp->getId(), $closed->getId()], $collision->groupIds);
        self::assertFalse($collision->usedByInvoice);
        // 991048 and 991049 are free, but four payments do not fit in front of the invoice.
        self::assertNotNull($collision->suggestedFirst);
        self::assertSame('991051', (string) $collision->suggestedFirst);
        self::assertNull($this->checker->findSeriesCollision($bankAccount->getId(), $collision->suggestedFirst, 4));

        $invoiceCollision = $this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991048'), 4);

        self::assertNotNull($invoiceCollision);
        self::assertSame('991050', (string) $invoiceCollision->collidingSymbol);
        self::assertSame([], $invoiceCollision->groupIds);
        self::assertTrue($invoiceCollision->usedByInvoice);
    }

    /** A paid payment does not take its symbol, but a new series must not start inside the series of its group. */
    public function testSuggestedSeriesSkipsPaidPayments(): void
    {
        $bankAccount = $this->createBankAccount();
        $group = $this->createGroup($bankAccount);
        $this->createPayment($group, '991045');
        $this->createPayment($group, '991046')->completeManually(new DateTimeImmutable(), 'Pokladník');
        $this->createPayment($group, '991047');
        $this->createPayment($group, '991048')->cancel(new DateTimeImmutable());
        $this->entityManager->flush();

        self::assertNull($this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991046'), 1));

        $collision = $this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('991045'), 1);

        self::assertNotNull($collision);
        self::assertSame('991048', (string) $collision->suggestedFirst);
    }

    public function testNothingIsSuggestedWhenNoFreeSeriesIsLeft(): void
    {
        $bankAccount = $this->createBankAccount();
        $this->createPayment($this->createGroup($bankAccount), '9999999998');

        $collision = $this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('9999999998'), 2);

        self::assertNotNull($collision);
        self::assertNull($collision->suggestedFirst);

        $this->expectException(InvalidVariableSymbol::class);
        $this->checker->findSeriesCollision($bankAccount->getId(), new VariableSymbol('9999999999'), 2);
    }

    private function createBankAccount(): BankAccount
    {
        $account = $this->createBankAccountFixture(token: 'token');
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function createGroup(BankAccount $bankAccount, string $name = 'Skupina'): Group
    {
        $group = new Group(
            [1],
            null,
            $name,
            new Group\PaymentDefaults(null, null, null, null),
            new DateTimeImmutable(),
            [EmailType::PAYMENT_INFO => new EmailTemplate('', '')],
            null,
            $bankAccount,
            new BankAccountAccessCheckerStub(),
            new OAuthsAccessCheckerStub(),
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        return $group;
    }

    private function createPayment(Group $group, string $variableSymbol): Payment
    {
        $payment = new Payment(
            $group,
            'Platba',
            [],
            MoneyFactory::fromDecimal('150.00'),
            new \Cake\Chronos\ChronosDate('2026-03-20'),
            new VariableSymbol($variableSymbol),
            null,
            null,
            '',
        );
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        return $payment;
    }

    private function createSequence(BankAccount $bankAccount, int $sequenceId): InvoiceSequence
    {
        $sequence = $this->createInvoiceSequenceFixture($bankAccount, $sequenceId);
        $this->entityManager->persist($sequence);
        $this->entityManager->flush();

        return $sequence;
    }

    private function createInvoice(InvoiceSequence $sequence, BankAccount $bankAccount, string $invoiceNumber, string $variableSymbol): Invoice
    {
        return $this->createInvoiceFixture($sequence, $bankAccount, $invoiceNumber, $variableSymbol, '150.00', InvoicePaymentType::TRANSFER, false);
    }

    private function persistInvoice(Invoice $invoice): void
    {
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();
    }
}
