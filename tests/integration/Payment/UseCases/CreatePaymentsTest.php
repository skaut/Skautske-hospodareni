<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Model\Common\Services\EventBus;
use App\Model\Infrastructure\Repositories\Payment\GroupRepository;
use App\Model\Infrastructure\Repositories\Payment\PaymentRepository;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Payment\Commands\Payment\CreatePayment;
use App\Model\Payment\Commands\Payment\CreatePayments;
use App\Model\Payment\Handlers\Payment\CreatePaymentsHandler;
use App\Model\Payment\Services\VariableSymbolCollisionChecker;
use App\Model\Utils\MoneyFactory;
use DateTimeImmutable;
use Helpers;
use Hskauting\Tests\NullEventBus;
use IntegrationTest;
use InvalidArgumentException;
use RuntimeException;
use Stubs\BankAccountAccessCheckerStub;
use Stubs\OAuthsAccessCheckerStub;

final class CreatePaymentsTest extends IntegrationTest
{
    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [
            Group::class,
            Payment::class,
        ];
    }

    protected function _before(): void
    {
        $this->tester->useConfigFiles(['config/doctrine.neon']);

        parent::_before();

        (new GroupRepository($this->entityManager, new NullEventBus()))->save(new Group(
            [1],
            null,
            'Skupina',
            Helpers::createEmptyPaymentDefaults(),
            new DateTimeImmutable(),
            [EmailType::PAYMENT_INFO => new EmailTemplate('', '')],
            null,
            null,
            new BankAccountAccessCheckerStub(),
            new OAuthsAccessCheckerStub(),
        ));
    }

    public function testAllPaymentsAreAdded(): void
    {
        $this->createHandler(new NullEventBus())(new CreatePayments(1, [
            $this->createPayment('Jana', '101'),
            $this->createPayment('Petr', '102'),
        ]));

        $this->tester->seeNumRecords(2, 'pa_payment');
    }

    /** The second payment fails after the first one was written, so the first one must be taken back. */
    public function testFailureInTheMiddleAddsNoPayment(): void
    {
        $eventBus = new class implements EventBus {
            private int $events = 0;

            public function handle(object $event): void
            {
                if (++$this->events === 2) {
                    throw new RuntimeException('Failed in the middle');
                }
            }
        };

        try {
            $this->createHandler($eventBus)(new CreatePayments(1, [
                $this->createPayment('Jana', '101'),
                $this->createPayment('Petr', '102'),
            ]));
            self::fail('The second payment should have failed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Failed in the middle', $exception->getMessage());
        }

        $this->tester->seeNumRecords(0, 'pa_payment');
    }

    public function testPaymentOfAnotherGroupIsRefusedBeforeSaving(): void
    {
        try {
            $this->createHandler(new NullEventBus())(new CreatePayments(1, [
                $this->createPayment('Jana', '101'),
                $this->createPayment('Petr', '102', 2),
            ]));
            self::fail('The payment of another group should have been refused.');
        } catch (InvalidArgumentException) {
        }

        $this->tester->seeNumRecords(0, 'pa_payment');
        self::assertTrue($this->entityManager->isOpen());
    }

    private function createHandler(EventBus $eventBus): CreatePaymentsHandler
    {
        $payments = new PaymentRepository($this->entityManager, $eventBus);

        return new CreatePaymentsHandler(
            $payments,
            new GroupRepository($this->entityManager, $eventBus),
            new VariableSymbolCollisionChecker($payments, new InvoiceRepository($this->entityManager)),
        );
    }

    private function createPayment(string $name, string $variableSymbol, int $groupId = 1): CreatePayment
    {
        return new CreatePayment(
            $groupId,
            $name,
            [],
            MoneyFactory::fromDecimal('100.00'),
            Helpers::getValidDueDate(),
            null,
            new VariableSymbol($variableSymbol),
            null,
            '',
        );
    }
}
