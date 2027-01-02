<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Repositories\Payment;

use App\Model\Payment\EmailType;
use App\Model\Payment\Group;
use App\Model\Payment\Payment;
use App\Model\Payment\PaymentNotFound;
use App\Model\Payment\Summary;
use App\Model\Payment\VariableSymbol;
use App\Model\Utils\MoneyFactory;
use Cake\Chronos\ChronosDate;
use Helpers;
use Hskauting\Tests\NullEventBus;
use IntegrationTest;
use Money\Money;

use function array_fill;
use function array_map;
use function array_merge;
use function assert;

class PaymentRepositoryTest extends IntegrationTest
{
    private const TABLE = 'pa_payment';

    private const PAYMENT_ROW = [
        'group_id' => 1,
        'name' => 'Test',
        'amount' => 200.0,
        'due_date' => '2017-10-29',
        'note' => '',
        'state' => Payment\State::PREPARING,
        'variable_symbol' => '100',
    ];

    private PaymentRepository $repository;

    /** @return string[] */
    public function getTestedAggregateRoots(): array
    {
        return [
            Payment::class,
            Group::class,
            Payment\SentEmail::class,
        ];
    }

    protected function _before(): void
    {
        $this->tester->useConfigFiles(['config/doctrine.neon']);

        parent::_before();

        $this->repository = new PaymentRepository($this->entityManager, new NullEventBus());
    }

    public function testFindNotSavedPaymentThrowsException(): void
    {
        $this->expectException(PaymentNotFound::class);

        $this->repository->find(10);
    }

    public function testFind(): void
    {
        $data = self::PAYMENT_ROW;

        $this->addGroupWithId(1);
        $this->addPayments([$data]);

        $payment = $this->repository->find(1);

        $this->assertSame($data['group_id'], $payment->getGroupId());
        $this->assertSame($data['name'], $payment->getName());
        $this->assertTrue(Money::CZK((int) $data['amount'])->equals($payment->getAmount()));
        $this->assertEquals(new ChronosDate($data['due_date']), $payment->getDueDate());
        $this->assertTrue($payment->getState()->equalsValue($data['state']), "Payment is not should be 'preparing'");
        $this->assertEquals(new VariableSymbol($data['variable_symbol']), $payment->getVariableSymbol(), 'Variable symbol doesn\'t match');
    }

    public function testFindWithTransaction(): void
    {
        $data = array_merge([
            'transactionId' => '123456',
            'transaction_payer' => 'František Maša',
            'transaction_note' => 'Poznámka',
            'bank_account' => (string) Helpers::createAccountNumber(),
        ], self::PAYMENT_ROW);

        $this->addGroupWithId(1);
        $this->addPayments([$data]);

        $payment = $this->repository->find(1);

        $expectedTransaction = new \App\Model\Common\Embeddable\Transaction(
            $data['transactionId'],
            $data['bank_account'],
            $data['transaction_payer'],
            $data['transaction_note'],
            null,
        );

        $actualTransaction = $payment->getTransaction();
        $this->assertNotNull($actualTransaction);
        $this->assertTrue($expectedTransaction->equals($actualTransaction));
    }

    public function testFindWithSentEmails(): void
    {
        $this->addPayments([self::PAYMENT_ROW]);

        $sentEmail = [
            'payment_id' => 1,
            'time' => '2019-12-24 12:45:41',
            'type' => EmailType::PAYMENT_INFO,
            'sender_name' => 'Petr Svetr',
        ];
        $this->tester->haveInDatabase('pa_payment_sent_emails', $sentEmail);

        $emailRow = $this->repository->find(1)->getSentEmails();

        $this->assertCount(1, $emailRow);
        $this->assertSame($sentEmail['time'], $emailRow[0]->getTime()->format('Y-m-d H:i:s'));
        $this->assertSame($sentEmail['type'], $emailRow[0]->getType()->toString());
        $this->assertSame($sentEmail['sender_name'], $emailRow[0]->getSenderName());
    }

    public function testFindSplitPaymentSource(): void
    {
        $this->addGroupWithId(1);
        $this->addPayments([
            self::PAYMENT_ROW,
            array_merge(self::PAYMENT_ROW, [
                'variable_symbol' => '101',
                'split_from_payment_id' => 1,
            ]),
        ]);

        $payment = $this->repository->find(2);

        $this->assertSame(1, $payment->getSplitFromPaymentId());
    }

    public function testGetMaxVariableSymbolForNoPaymentIsNull(): void
    {
        $this->assertNull($this->repository->getMaxVariableSymbol(10));
    }

    public function testGetMaxVariableSymbol(): void
    {
        $payments = array_fill(0, 5, self::PAYMENT_ROW);

        $payments[2]['variable_symbol'] = '100';
        $payments[3]['variable_symbol'] = '0100';
        $payments[4]['variable_symbol'] = '1000';

        $this->addGroupWithId(1);
        $this->addPayments($payments);

        $this->assertEquals(new VariableSymbol('1000'), $this->repository->getMaxVariableSymbol(1));
    }

    /** The symbols are stored as texts, where 999 comes after 1000. */
    public function testGetMaxVariableSymbolComparesNumbers(): void
    {
        $this->addGroupWithId(1);
        $this->addPayments([
            array_merge(self::PAYMENT_ROW, ['variable_symbol' => '999']),
            array_merge(self::PAYMENT_ROW, ['variable_symbol' => '1000']),
            array_merge(self::PAYMENT_ROW, ['variable_symbol' => '5000', 'state' => Payment\State::CANCELED]),
        ]);

        $this->assertEquals(new VariableSymbol('1000'), $this->repository->getMaxVariableSymbol(1));
    }

    public function testExistsPaymentWithVariableSymbolInGroup(): void
    {
        $this->addGroupWithId(1);
        $this->addGroupWithId(2);
        $this->addPayments([
            self::PAYMENT_ROW,
            array_merge(self::PAYMENT_ROW, [
                'group_id' => 2,
                'variable_symbol' => '200',
            ]),
        ]);

        $this->assertTrue($this->repository->existsPaymentWithVariableSymbolInGroup(1, new VariableSymbol('100')));
        $this->assertFalse($this->repository->existsPaymentWithVariableSymbolInGroup(1, new VariableSymbol('200')));
        $this->assertFalse($this->repository->existsPaymentWithVariableSymbolInGroup(1, new VariableSymbol('100'), 1));
    }

    public function testFindOpenByGroupsReturnsOnlyPaymentsLeftToPair(): void
    {
        $this->addGroupWithId(1);
        $this->addGroupWithId(2);
        $this->addGroupWithId(3);
        $this->addPayments([
            self::PAYMENT_ROW,
            array_merge(self::PAYMENT_ROW, ['state' => Payment\State::COMPLETED]),
            array_merge(self::PAYMENT_ROW, ['variable_symbol' => null]),
            array_merge(self::PAYMENT_ROW, ['group_id' => 2]),
            array_merge(self::PAYMENT_ROW, ['group_id' => 3]),
        ]);

        $this->assertSame(
            [1, 4],
            array_map(static fn (Payment $payment): int => $payment->getId(), $this->repository->findOpenByGroups([1, 2])),
        );
        $this->assertSame([], $this->repository->findOpenByGroups([]));
    }

    public function testFindGroupIdsWithOpenPaymentsLeavesOutGroupsWithNothingToPair(): void
    {
        $this->addGroupWithId(1);
        $this->addGroupWithId(2);
        $this->addGroupWithId(3);
        $this->addGroupWithId(4);
        $this->addPayments([
            self::PAYMENT_ROW,
            self::PAYMENT_ROW,
            array_merge(self::PAYMENT_ROW, ['group_id' => 2, 'state' => Payment\State::COMPLETED]),
            array_merge(self::PAYMENT_ROW, ['group_id' => 2, 'variable_symbol' => null]),
            array_merge(self::PAYMENT_ROW, ['group_id' => 3]),
            array_merge(self::PAYMENT_ROW, ['group_id' => 4]),
        ]);

        $this->assertSame([1, 3], $this->repository->findGroupIdsWithOpenPayments([1, 2, 3]));
        $this->assertSame([], $this->repository->findGroupIdsWithOpenPayments([]));
    }

    public function testSummarizeByGroupReturnsCorrectStats(): void
    {
        $payments = [
            [1, 300, Payment\State::PREPARING],
            [1, 300, Payment\State::PREPARING],
            [1, 100, Payment\State::COMPLETED],
            [1, 100, Payment\State::COMPLETED],

            [2, 100, Payment\State::PREPARING],
            [2, 100, Payment\State::PREPARING],
            [2, 300, Payment\State::COMPLETED],
            [2, 300, Payment\State::COMPLETED],
        ];

        $paymentRows = array_map(static function (array $payment): array {
            return [
                'group_id' => $payment[0],
                'name' => 'Test',
                'amount' => $payment[1] * 100,
                'due_date' => '2017-10-29',
                'note' => '',
                'state' => $payment[2],
                'variable_symbol' => '100',
            ];
        }, $payments);

        $this->addGroupWithId(1);
        $this->addGroupWithId(2);
        $this->addPayments($paymentRows);

        $result = $this->repository->summarizeByGroup([1, 2]);

        $this->assertCount(2, $result, 'There should be two items for two groups');

        $expectedSummaries = [
            1 => [
                Payment\State::PREPARING => new Summary(2, MoneyFactory::fromDecimal('600.00')),
                Payment\State::COMPLETED => new Summary(2, MoneyFactory::fromDecimal('200.00')),
            ],
            2 => [
                Payment\State::PREPARING => new Summary(2, MoneyFactory::fromDecimal('200.00')),
                Payment\State::COMPLETED => new Summary(2, MoneyFactory::fromDecimal('600.00')),
            ],
        ];

        foreach ($expectedSummaries as $groupId => $summaries) {
            $this->assertCount(2, $result[$groupId], 'There should be 2 items for 2 states');
            foreach ($summaries as $state => $expectedSummary) {
                $actualSummary = $result[$groupId][$state];
                assert($expectedSummary instanceof Summary);
                assert($actualSummary instanceof Summary);

                $this->assertSame($expectedSummary->getCount(), $actualSummary->getCount());
                $this->assertTrue($expectedSummary->getAmount()->equals($actualSummary->getAmount()));
            }
        }
    }

    public function testRemove(): void
    {
        $this->addGroupWithId(1);

        $this->tester->haveInDatabase(self::TABLE, [
            'group_id' => 1,
            'name' => 'Test',
            'amount' => 120,
            'due_date' => '2017-10-29',
            'note' => '',
            'state' => Payment\State::PREPARING,
            'variable_symbol' => '100',
        ]);

        $payment = $this->repository->find(1);

        $this->repository->remove($payment);

        $this->tester->dontSeeInDatabase(self::TABLE, ['id' => 1]);
    }

    private function addGroupWithId(int $id): void
    {
        $this->tester->haveInDatabase('pa_group', [
            'id' => $id,
            'name' => 'test',
            'state' => Group::STATE_OPEN,
            'note' => '',
        ]);
    }

    /** @param mixed[] $payments */
    private function addPayments(array $payments): void
    {
        foreach ($payments as $payment) {
            $this->tester->haveInDatabase(self::TABLE, $payment);
        }
    }
}
