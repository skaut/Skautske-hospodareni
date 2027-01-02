<?php

declare(strict_types=1);

namespace App\Model\Payment;

use App\Model\Common\Repositories\IParticipantRepository;
use App\Model\Common\Repositories\IUserRepository;
use App\Model\DTO\Participant\PaymentDetails;
use App\Model\DTO\Payment as DTO;
use App\Model\Event\Exception\CampInvitationNotFound;
use App\Model\Event\SkautisCampId;
use App\Model\Google\OAuthId;
use App\Model\Payment\Group\PaymentDefaults;
use App\Model\Payment\Group\SkautisEntity;
use App\Model\Payment\Group\Type;
use App\Model\Payment\Payment\State;
use App\Model\Payment\Repositories\IBankAccountRepository;
use App\Model\Payment\Repositories\IGroupRepository;
use App\Model\Payment\Repositories\IPaymentRepository;
use App\Model\Payment\Services\IBankAccountAccessChecker;
use App\Model\Payment\Services\IOAuthAccessChecker;
use App\Model\Payment\Services\VariableSymbolCollisionChecker;
use App\Utils\CzechStringComparator;
use Assert\Assert;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Skautis\Skautis;
use stdClass;

use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function reset;
use function usort;

class PaymentService
{
    public function __construct(
        private Skautis $skautis,
        private IGroupRepository $groups,
        private IParticipantRepository $participantRepository,
        private IPaymentRepository $payments,
        private IBankAccountRepository $bankAccounts,
        private IBankAccountAccessChecker $bankAccountAccessChecker,
        private IOAuthAccessChecker $oAuthAccessChecker,
        private IUserRepository $users,
        private VariableSymbolCollisionChecker $variableSymbolCollisionChecker,
    ) {
    }

    public function findPayment(int $id): ?DTO\Payment
    {
        try {
            return DTO\PaymentFactory::create($this->payments->find($id));
        } catch (PaymentNotFound) {
            return null;
        }
    }

    public function cancelPayment(int $pid): void
    {
        $payment = $this->payments->find($pid);
        $payment->cancel(new DateTimeImmutable());

        $this->payments->save($payment);
    }

    public function completePayment(int $id): void
    {
        $payment = $this->payments->find($id);
        $payment->completeManually(new DateTimeImmutable(), $this->users->getCurrentUser()->getName());

        $this->payments->save($payment);
    }

    /**
     * GROUP.
     */

    /**
     * @param int[] $ids
     *
     * @return DTO\Group[]
     */
    public function findGroupsByIds(array $ids): array
    {
        Assert::thatAll($ids)->integer();
        $groups = $this->groups->findByIds($ids);

        return array_map(
            function (Group $g) {
                return DTO\GroupFactory::create($g);
            },
            $groups,
        );
    }

    /**
     * @param int[] $groupIds
     *
     * @return Summary[][]
     */
    public function getGroupSummaries(array $groupIds): array
    {
        return $this->payments->summarizeByGroup($groupIds);
    }

    /** @param EmailTemplate[] $emails */
    public function createGroup(
        int $unitId,
        ?SkautisEntity $skautisEntity,
        string $label,
        PaymentDefaults $paymentDefaults,
        array $emails,
        ?OAuthId $oAuthId,
        ?int $bankAccountId,
        bool $remindersEnabled = false,
        bool $automaticPairingEnabled = false,
        ?int $pairingDaysBack = null,
        ?int $reminderDaysAfterDue = null,
    ): int {
        $now = new DateTimeImmutable();
        $bankAccount = $bankAccountId !== null ? $this->bankAccounts->find($bankAccountId) : null;

        $group = new Group(
            [$unitId],
            $skautisEntity,
            $label,
            $paymentDefaults,
            $now,
            $emails,
            $oAuthId,
            $bankAccount,
            $this->bankAccountAccessChecker,
            $this->oAuthAccessChecker,
            $remindersEnabled,
        );

        $group->setAutomaticPairingEnabled($automaticPairingEnabled);
        $group->setPairingDaysBack($pairingDaysBack);
        $group->configureAutomaticReminders($remindersEnabled, $reminderDaysAfterDue);

        $this->groups->save($group);

        return (int) $group->getId();
    }

    /** @param EmailTemplate[] $emails */
    public function updateGroup(
        int $id,
        string $name,
        PaymentDefaults $paymentDefaults,
        array $emails,
        ?OAuthId $oAuthId,
        ?int $bankAccountId,
        bool $remindersEnabled = false,
        bool $automaticPairingEnabled = false,
        ?int $pairingDaysBack = null,
        ?int $reminderDaysAfterDue = null,
    ): void {
        $group = $this->groups->find($id);
        $bankAccount = $bankAccountId !== null ? $this->bankAccounts->find($bankAccountId) : null;

        if ($bankAccountId !== $group->getBankAccountId()) {
            $this->variableSymbolCollisionChecker->assertGroupCanUseBankAccount($group, $bankAccount);
        }

        $group->update($name, $paymentDefaults, $oAuthId, $bankAccount, $this->bankAccountAccessChecker, $this->oAuthAccessChecker, $remindersEnabled);
        $group->setAutomaticPairingEnabled($automaticPairingEnabled);
        $group->setPairingDaysBack($pairingDaysBack);
        $group->configureAutomaticReminders($remindersEnabled, $reminderDaysAfterDue);

        foreach (EmailType::getAvailableValues() as $typeKey) {
            $type = EmailType::get($typeKey);

            if (isset($emails[$typeKey])) {
                $group->updateEmail($type, $emails[$typeKey]);
                continue;
            }

            $group->disableEmail($type);
        }

        $this->groups->save($group);
    }

    public function getGroup(int $id): ?DTO\Group
    {
        try {
            $group = $this->groups->find($id);

            return DTO\GroupFactory::create($group);
        } catch (GroupNotFound) {
        }

        return null;
    }

    public function openGroup(int $id, string $note): void
    {
        $group = $this->groups->find($id);
        $group->open($note);
        $this->groups->save($group);
    }

    public function closeGroup(int $id, string $note): void
    {
        $group = $this->groups->find($id);
        $group->close($note);
        $this->groups->save($group);
    }

    public function getMaxVariableSymbol(int $groupId): ?VariableSymbol
    {
        return $this->payments->getMaxVariableSymbol($groupId);
    }

    /**
     * vrací nejvyšší hodnotu VS uvedenou ve skupině pro nezrušené platby.
     */
    public function getNextVS(int $groupId): ?VariableSymbol
    {
        $maxVs = $this->payments->getMaxVariableSymbol($groupId);

        if ($maxVs !== null) {
            return $maxVs->increment();
        }

        $group = $this->groups->find($groupId);

        return $group->getPaymentDefaults()->getNextVariableSymbol();
    }

    /**
     * REGISTRATION.
     */

    /**
     * seznam osob z registrace.
     *
     * @param int[] $units
     * @param int   $groupId ID platebni skupiny, podle ktere se filtruji osoby bez platby
     *
     * @return mixed[]
     */
    // phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    public function getPersonsFromRegistrationWithoutPayment(array $units, int $groupId): array
    {
        $result = [];

        $group = $this->getGroup($groupId);

        if ($group === null || ! array_intersect($group->getUnitIds(), $units)) {
            throw new InvalidArgumentException('Nebyla nalezena platební skupina');
        }

        $persons = $this->getPersonFromRegistration($group->getSkautisId(), true);

        if (is_array($persons)) {
            usort(
                $persons,
                function (stdClass $a, stdClass $b) {
                    return CzechStringComparator::compare($a->Person, $b->Person);
                },
            );

            $personsWithPayment = $this->getPersonsWithActivePayment($groupId);
            $persons = array_filter(
                $persons,
                function ($v) use ($personsWithPayment) {
                    return ! in_array($v->ID_Person, $personsWithPayment);
                },
            );

            // One person may be registered in more units of the unit tree, e.g. as a regular member in one
            // and as a guest for free in another. The registration to be paid must not get lost.
            foreach ($persons as $p) {
                $registered = $result[$p->ID_Person] ?? null;
                if ($registered !== null && (float) $registered['AmountTotal'] >= (float) $p->AmountTotal) {
                    continue;
                }

                $result[$p->ID_Person] = (array) $p;
            }
        }

        return $result;
    }

    /** @return stdClass[] */
    public function getPersonFromRegistration(?int $registrationId, bool $includeChild = true): array
    {
        $persons = $this->skautis->org->PersonRegistrationAll([
            'ID_UnitRegistration' => $registrationId,
            'IncludeChild' => $includeChild,
        ]);

        if (! is_array($persons)) {
            return [];
        }

        usort($persons, fn ($one, $two) => CzechStringComparator::compare($one->Person, $two->Person));

        return $persons;
    }

    /** @return mixed[] format array("add" => [], "remove" => []) */
    public function getJournalChangesAfterRegistration(int $unitId, int $year): array
    {
        $changes = ['add' => [], 'remove' => []];

        $registrations = $this->skautis->org->UnitRegistrationAll(['ID_Unit' => $unitId, 'Year' => $year]);

        if (! is_array($registrations) || count($registrations) < 1) {
            return $changes;
        }

        $registrationId = reset($registrations)->ID;
        $registration = $this->getPersonFromRegistration($registrationId, false);

        $regCategories = [];
        foreach ($this->skautis->org->RegistrationCategoryAll(['ID_UnitRegistration' => $registrationId]) as $rc) {
            $regCategories[$rc->ID] = $rc->IsJournal;
        }

        $unitJournals = $this->skautis->Journal->PersonJournalAllUnit(['ID_Unit' => $unitId, 'ShowHistory' => false, 'IncludeChild' => true]);

        // seznam osob s casopisem
        $personIdsWithJournal = [];
        foreach ($unitJournals as $journal) {
            $personIdsWithJournal[$journal->ID_Person] = true;
        }

        foreach ($registration as $p) {
            $isRegisteredWithJournal = $regCategories[$p->ID_RegistrationCategory];
            $hasPersonJournal = array_key_exists($p->ID_Person, $personIdsWithJournal);
            if ($hasPersonJournal && ! $isRegisteredWithJournal) {
                $changes['remove'][] = $p->Person;
            } elseif (! $hasPersonJournal && $isRegisteredWithJournal) {
                $changes['add'][] = $p->Person;
            }
        }

        return $changes;
    }

    public function getRegistrationYear(int $registrationId): ?int
    {
        $registration = $this->skautis->org->UnitRegistrationDetail(['ID' => $registrationId]);

        return $registration->Year ?? null;
    }

    /**
     * vrací seznam id táborů se založenou aktivní skupinou.
     *
     * @return mixed[]
     */
    public function getCampIds(): array
    {
        $groups = $this->groups->findBySkautisEntityType(Type::get(Type::CAMP));

        return array_map(
            function (Group $group) {
                return ($group->getObject() ?? throw new LogicException('Group has no SkautIS object.'))->getId();
            },
            $groups,
        );
    }

    /**
     * Gives consecutive variable symbols to the payments without one, to all of them or to none.
     *
     * @param VariableSymbol|null $first null continues from the highest symbol of the group
     *
     * @throws MissingVariableSymbol        the group has nothing to continue from
     * @throws InvalidVariableSymbol        the series does not fit in the digits of a variable symbol
     * @throws VariableSymbolSeriesOccupied some symbol of the series is taken on the same bank account
     */
    public function generateVs(int $gid, ?VariableSymbol $first = null): int
    {
        $group = $this->groups->find($gid);
        $first ??= $this->getNextVS($gid) ?? throw new MissingVariableSymbol();
        $payments = $this->findPaymentsWithoutVs($gid);

        $collision = $this->findVsSeriesCollision($group->getBankAccountId(), $first, count($payments));

        if ($collision !== null) {
            throw new VariableSymbolSeriesOccupied($collision);
        }

        foreach ($payments as $index => $payment) {
            $payment->updateVariableSymbol($first->increment($index));
        }

        $this->payments->saveMany($payments);

        return count($payments);
    }

    public function countPaymentsWithoutVs(int $groupId): int
    {
        return count($this->findPaymentsWithoutVs($groupId));
    }

    /**
     * Why the given number of variable symbols cannot be generated from the first one, null when it can.
     *
     * @throws InvalidVariableSymbol the series does not fit in the digits of a variable symbol
     */
    public function findVsSeriesCollision(?int $bankAccountId, VariableSymbol $first, int $count): ?VariableSymbolSeriesCollision
    {
        return $this->variableSymbolCollisionChecker->findSeriesCollision($bankAccountId, $first, $count);
    }

    /** @return list<Payment> */
    private function findPaymentsWithoutVs(int $groupId): array
    {
        return array_values(array_filter(
            $this->payments->findByGroup($groupId),
            static fn (Payment $payment): bool => $payment->getVariableSymbol() === null
                && $payment->getState()->equalsValue(State::PREPARING),
        ));
    }

    /** @return int[] */
    public function getPersonsWithActivePayment(int $groupId): array
    {
        $payments = $this->payments->findByGroup($groupId);

        $payments = array_filter(
            $payments,
            function (Payment $payment) {
                return $payment->getPersonId() !== null && ! $payment->getState()->equalsValue(State::CANCELED);
            },
        );

        return array_map(
            function (Payment $p): int {
                return (int) $p->getPersonId();
            },
            $payments,
        );
    }

    /**
     * @return PaymentDetails[]
     *
     * @throws CampInvitationNotFound
     */
    public function getParticipantPaymentDetails(SkautisCampId $skautisCampId): array
    {
        return $this->participantRepository->findByPaymentDetail($skautisCampId);
    }
}
