<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Model\Bank\Entity\BankAccount;
use App\Model\Common\Services\CommandBus;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Entity\InvoiceItem;
use App\Model\Invoice\Entity\InvoiceSequence;
use App\Model\Payment\Commands\Payment\CreatePayment;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Utils\MoneyFactory;
use BankingFixtures;
use Helpers;
use IntegrationTest;

use function array_map;
use function array_values;

class PaymentServiceTest extends IntegrationTest
{
    use BankingFixtures;

    private PaymentService $service;

    private IPaymentRepository $paymentRepository;

    private CommandBus $commandBus;

    /** @return string[] */
    public function getTestedAggregateRoots(): array
    {
        return [
            Group::class,
            Payment::class,
            BankAccount::class,
            InvoiceSequence::class,
            Invoice::class,
            InvoiceItem::class,
        ];
    }

    public function _before(): void
    {
        $this->tester->useConfigFiles(['PaymentServiceTest.neon']);

        parent::_before();

        $this->service = $this->tester->grabService(PaymentService::class);
        $this->paymentRepository = $this->tester->grabService(IPaymentRepository::class);
        $this->commandBus = $this->tester->grabService(CommandBus::class);
    }

    /** @see https://github.com/skaut/Skautske-hospodareni/issues/387 */
    public function testGenerateVSForMultiplePayments(): void
    {
        $paymentDefaults = new Group\PaymentDefaults(null, null, null, new VariableSymbol('1'));
        $emails = Helpers::createEmails();

        $this->service->createGroup(10, null, 'test group', $paymentDefaults, $emails, null, null);

        for ($i = 0; $i < 5; ++$i) {
            $this->createPaymentWithoutVariableSymbol(1);
        }

        $this->service->generateVs(1);

        $payments = $this->paymentRepository->findByGroup(1);
        $expectedVariableSymbols = [1, 2, 3, 4, 5];

        foreach ($expectedVariableSymbols as $index => $variableSymbol) {
            $this->assertSame($variableSymbol, $payments[$index]->getVariableSymbol()?->toInt());
        }
    }

    /** Nothing is generated until the whole series is free, also when the user chooses its start. */
    public function testGenerateVsRefusesOccupiedSeriesAndContinuesFromChosenSymbol(): void
    {
        $bankAccount = $this->createBankAccountFixture(token: 'token');
        $this->entityManager->persist($bankAccount);
        $this->entityManager->flush();

        $emails = Helpers::createEmails();
        $groupId = $this->service->createGroup(10, null, 'Oddíl', new Group\PaymentDefaults(null, null, null, new VariableSymbol('991044')), $emails, null, $bankAccount->getId());
        $otherGroupId = $this->service->createGroup(10, null, 'Tábor', new Group\PaymentDefaults(null, null, null, null), $emails, null, $bankAccount->getId());
        $this->createPaymentWithVariableSymbol($otherGroupId, '991045');
        $this->createPaymentWithVariableSymbol($otherGroupId, '991046');

        for ($i = 0; $i < 3; ++$i) {
            $this->createPaymentWithoutVariableSymbol($groupId);
        }

        foreach ([null, '991043'] as $first) {
            try {
                $this->service->generateVs($groupId, $first === null ? null : new VariableSymbol($first));
                self::fail('The occupied series must be refused.');
            } catch (VariableSymbolSeriesOccupied $exception) {
                self::assertSame('991045', (string) $exception->collision->collidingSymbol);
                self::assertSame(['skupina „Tábor“'], $exception->collision->occupiedBy);
                self::assertSame('991047', (string) $exception->collision->suggestedFirst);
                self::assertSame(3, $this->service->countPaymentsWithoutVs($groupId));
            }
        }

        self::assertSame(3, $this->service->generateVs($groupId, new VariableSymbol('991047')));
        self::assertSame(
            [991047, 991048, 991049],
            array_map(
                static fn (Payment $payment): ?int => $payment->getVariableSymbol()?->toInt(),
                array_values($this->paymentRepository->findByGroup($groupId)),
            ),
        );
        self::assertSame('991050', (string) $this->service->getNextVS($groupId));
    }

    private function createPaymentWithVariableSymbol(int $groupId, string $variableSymbol): void
    {
        $this->commandBus->handle(
            new CreatePayment($groupId, 'test', [], MoneyFactory::fromDecimal('100.00'), Helpers::getValidDueDate(), null, new VariableSymbol($variableSymbol), null, ''),
        );
    }

    private function createPaymentWithoutVariableSymbol(int $groupId): void
    {
        $this->commandBus->handle(
            new CreatePayment($groupId, 'test', [], MoneyFactory::fromDecimal('100.00'), Helpers::getValidDueDate(), null, null, null, ''),
        );
    }
}
