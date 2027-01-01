<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Repositories\Payment;

use App\Model\Infrastructure\Repositories\AggregateRepository;
use App\Model\Payment\EmailType;
use App\Model\Payment\Group;
use App\Model\Payment\Payment;
use App\Model\Payment\Payment\State;
use App\Model\Payment\PaymentNotFound;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\Summary;
use App\Model\Payment\VariableSymbol;
use Assert\Assert;
use Cake\Chronos\ChronosDate;
use Money\Money;

use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_values;

final class PaymentRepository extends AggregateRepository implements IPaymentRepository
{
    private const STATE_ORDER = [
        State::PREPARING,
        State::COMPLETED,
        State::CANCELED,
    ];

    public function find(int $id): Payment
    {
        $payment = $this->getEntityManager()->find(Payment::class, $id);

        if (! $payment instanceof Payment) {
            throw new PaymentNotFound();
        }

        return $payment;
    }

    public function summarizeByGroup(array $groupIds): array
    {
        $states = [State::PREPARING, State::COMPLETED];

        $res = $this->getEntityManager()->createQueryBuilder()
            ->select('p.groupId as groupId, p.state as state, SUM(p.amount) as amount, COUNT(p.id) as number')
            ->from(Payment::class, 'p')
            ->where('p.groupId IN (:ids)')
            ->groupBy('groupId, state')
            ->having('state IN (:states)')
            ->setParameter('ids', $groupIds)
            ->setParameter('states', $states)
            ->getQuery()
            ->getResult();

        $amounts = array_fill_keys($groupIds, array_fill_keys($states, Money::CZK(0)));
        $counts = array_fill_keys($groupIds, array_fill_keys($states, 0));

        foreach ($res as $row) {
            $id = (int) $row['groupId'];
            $state = $row['state']->getValue();
            $amounts[$id][$state] = $amounts[$id][$state]->add(Money::CZK((int) $row['amount']));
            $counts[$id][$state] = (int) $row['number'];
        }

        $summaries = array_fill_keys($groupIds, []);

        foreach ($groupIds as $id) {
            foreach ($states as $state) {
                $summaries[$id][$state] = new Summary($counts[$id][$state], $amounts[$id][$state]);
            }
        }

        return $summaries;
    }

    public function findByGroup(int $groupId): array
    {
        return $this->findByMultipleGroups([$groupId]);
    }

    public function findByMultipleGroups(array $groupIds): array
    {
        Assert::thatAll($groupIds)->integer();

        if (empty($groupIds)) {
            return [];
        }

        return $this->getEntityManager()->createQueryBuilder()
            ->select('p, e')
            ->from(Payment::class, 'p')
            ->leftJoin('p.sentEmails', 'e')
            ->where('p.groupId IN (:groupIds)')
            ->orderBy('FIELD (p.state, :states)')
            ->addOrderBy('p.id')
            ->setParameter('groupIds', $groupIds)
            ->setParameter('states', self::STATE_ORDER)
            ->getQuery()
            ->getResult();
    }

    public function findDueAutomaticReminders(int $groupId, int $daysAfterDueDate, ChronosDate $today): array
    {
        $candidates = $this->getEntityManager()->createQueryBuilder()
            ->select('p, e')
            ->from(Payment::class, 'p')
            ->leftJoin('p.sentEmails', 'e')
            ->where('p.groupId = :groupId')
            ->andWhere('p.state = :state')
            ->andWhere('p.dueDate <= :dueOnOrBefore')
            ->andWhere('p.automaticReminderAt IS NULL')
            ->andWhere(
                'NOT EXISTS (SELECT 1 FROM '.Payment\SentEmail::class.' se WHERE se.payment = p AND se.type = :reminderType)',
            )
            ->setParameter('groupId', $groupId)
            ->setParameter('state', State::PREPARING)
            ->setParameter('dueOnOrBefore', $today->subDays($daysAfterDueDate)->format('Y-m-d'))
            ->setParameter('reminderType', EmailType::PAYMENT_REMINDER)
            ->orderBy('p.id')
            ->getQuery()
            ->getResult();

        // The query narrows the rows, the aggregate holds the rule.
        return array_values(array_filter(
            $candidates,
            static fn (Payment $payment): bool => $payment->isAutomaticReminderDue($daysAfterDueDate, $today),
        ));
    }

    public function save(Payment $payment): void
    {
        $this->saveAndDispatchEvents($payment);
    }

    public function saveMany(array $payments): void
    {
        if (empty($payments)) {
            return;
        }

        Assert::thatAll($payments)->isInstanceOf(Payment::class);

        // Each payment is saved on its own because of its events, only the transaction makes it all or none.
        $this->getEntityManager()->wrapInTransaction(function () use ($payments): void {
            foreach ($payments as $payment) {
                $this->saveAndDispatchEvents($payment);
            }
        });
    }

    public function remove(Payment $payment): void
    {
        $entityManager = $this->getEntityManager();

        $entityManager->remove($payment);
        $entityManager->flush();
    }

    public function removeMany(array $payments): void
    {
        Assert::thatAll($payments)->isInstanceOf(Payment::class);

        $entityManager = $this->getEntityManager();

        foreach ($payments as $payment) {
            $entityManager->remove($payment);
        }

        $entityManager->flush();
    }

    public function getMaxVariableSymbol(int $groupId): ?VariableSymbol
    {
        // The column is a text, + 0 compares the symbols as numbers; otherwise 999 would be higher than 1000.
        $highest = (int) $this->getEntityManager()->createQueryBuilder()
            ->select('MAX(p.variableSymbol + 0) as vs')
            ->from(Payment::class, 'p')
            ->where('p.groupId = :groupId')
            ->andWhere('p.state != :state')
            ->setParameter('groupId', $groupId)
            ->setParameter('state', State::CANCELED)
            ->getQuery()
            ->getSingleScalarResult();

        return $highest > 0
            ? new VariableSymbol((string) $highest)
            : null;
    }

    public function findUsedVariableSymbols(int $bankAccountId, VariableSymbol $from): array
    {
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('p.variableSymbol + 0 AS symbolNumber, p.state AS paymentState, g.name AS groupName, g.state AS groupState')
            ->from(Payment::class, 'p')
            ->innerJoin(Group::class, 'g', 'WITH', 'g.id = p.groupId')
            ->where('g.bankAccount.id = :bankAccountId')
            ->andWhere('p.state != :state')
            ->andWhere('p.variableSymbol + 0 >= :from')
            ->orderBy('p.id')
            ->setParameter('bankAccountId', $bankAccountId)
            ->setParameter('state', State::CANCELED)
            ->setParameter('from', $from->toInt())
            ->getQuery()
            ->getArrayResult();

        return array_values(array_map(
            static fn (array $row): array => [
                'number' => (int) $row['symbolNumber'],
                'isOpen' => $row['paymentState']->equalsValue(State::PREPARING),
                'groupName' => $row['groupName'],
                'isGroupOpen' => $row['groupState'] === Group::STATE_OPEN,
            ],
            $rows,
        ));
    }

    public function existsOpenPaymentWithVariableSymbolForBankAccount(
        int $bankAccountId,
        VariableSymbol $variableSymbol,
        ?int $excludePaymentId = null,
    ): bool {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->innerJoin(Group::class, 'g', 'WITH', 'g.id = p.groupId')
            ->where('g.bankAccount.id = :bankAccountId')
            ->andWhere('p.variableSymbol = :variableSymbol')
            ->andWhere('p.state = :state')
            ->setParameter('bankAccountId', $bankAccountId)
            ->setParameter('variableSymbol', $variableSymbol)
            ->setParameter('state', State::PREPARING);

        if ($excludePaymentId !== null) {
            $qb->andWhere('p.id != :excludePaymentId')
                ->setParameter('excludePaymentId', $excludePaymentId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function existsPaymentWithVariableSymbolInGroup(
        int $groupId,
        VariableSymbol $variableSymbol,
        ?int $excludePaymentId = null,
    ): bool {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->where('p.groupId = :groupId')
            ->andWhere('p.variableSymbol = :variableSymbol')
            ->setParameter('groupId', $groupId)
            ->setParameter('variableSymbol', $variableSymbol);

        if ($excludePaymentId !== null) {
            $qb->andWhere('p.id != :excludePaymentId')
                ->setParameter('excludePaymentId', $excludePaymentId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    public function findOpenByBankAccount(int $bankAccountId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->innerJoin(Group::class, 'g', 'WITH', 'g.id = p.groupId')
            ->where('g.bankAccount.id = :bankAccountId')
            ->andWhere('p.state = :state')
            ->andWhere('p.variableSymbol IS NOT NULL')
            ->setParameter('bankAccountId', $bankAccountId)
            ->setParameter('state', State::PREPARING)
            ->getQuery()
            ->getResult();
    }

    public function findOpenByGroups(array $groupIds): array
    {
        Assert::thatAll($groupIds)->integer();

        if ($groupIds === []) {
            return [];
        }

        return $this->getEntityManager()->createQueryBuilder()
            ->select('p')
            ->from(Payment::class, 'p')
            ->where('p.groupId IN (:groupIds)')
            ->andWhere('p.state = :state')
            ->andWhere('p.variableSymbol IS NOT NULL')
            ->setParameter('groupIds', $groupIds)
            ->setParameter('state', State::PREPARING)
            ->getQuery()
            ->getResult();
    }

    public function findGroupIdsWithOpenPayments(array $groupIds): array
    {
        Assert::thatAll($groupIds)->integer();

        if ($groupIds === []) {
            return [];
        }

        $ids = $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT p.groupId')
            ->from(Payment::class, 'p')
            ->where('p.groupId IN (:groupIds)')
            ->andWhere('p.state = :state')
            ->andWhere('p.variableSymbol IS NOT NULL')
            ->orderBy('p.groupId')
            ->setParameter('groupIds', $groupIds)
            ->setParameter('state', State::PREPARING)
            ->getQuery()
            ->getSingleColumnResult();

        return array_values(array_map('intval', $ids));
    }

    public function existsPairedPaymentForBankAccount(int $bankAccountId): bool
    {
        return (int) $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(Payment::class, 'p')
            ->innerJoin(Group::class, 'g', 'WITH', 'g.id = p.groupId')
            ->where('g.bankAccount.id = :bankAccountId')
            ->andWhere('p.transaction.id IS NOT NULL')
            ->setParameter('bankAccountId', $bankAccountId)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
