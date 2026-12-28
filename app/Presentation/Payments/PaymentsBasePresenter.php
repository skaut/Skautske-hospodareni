<?php

declare(strict_types=1);

namespace App\Presentation\Payments;

use App\BaseSectionPresenter;
use App\Components\Payment\MassAddForm;
use App\Components\Payment\MassAddPerson;
use App\Components\Payment\MassAddPersonList;
use App\Model\DTO\Participant\Participant;
use App\Model\DTO\Payment\Group;
use App\Model\Payment\ReadModel\Queries\EmailsByMemberQuery;
use App\Model\User\ReadModel\Queries\ActiveSkautisRoleQuery;
use App\Model\User\ReadModel\Queries\EditableUnitsQuery;

use function array_intersect;
use function array_keys;
use function in_array;
use function is_array;

abstract class PaymentsBasePresenter extends BaseSectionPresenter
{
    protected bool $isReadable;

    /** @var int[] */
    private array $editableUnits;

    /** @var int[] */
    private array $readableUnits;

    /** @var array<int, string> */
    private array $readableUnitNames = [];

    /** @var array<int, MassAddForm> forms by the person whose e-mails were not needed so far */
    private array $personsWithoutEmails = [];

    protected function startup(): void
    {
        parent::startup();

        $user = $this->getUser();
        $readableUnits = $this->unitService->getReadUnits($user);

        $role = $this->queryBus->handle(new ActiveSkautisRoleQuery());

        $this->editableUnits = array_map('\intval', array_keys($this->queryBus->handle(new EditableUnitsQuery($role))));
        $this->readableUnits = array_keys($readableUnits);
        $this->readableUnitNames = $readableUnits;
        $this->isEditable = in_array($this->unitId->toInt(), $this->editableUnits);

        if (isset($readableUnits[$this->unitId->toInt()])) {
            return;
        }

        $this->denyAccess();
    }

    protected function beforeRender(): void
    {
        parent::beforeRender();

        $this->loadMissingPersonEmails();

        $this->template->setParameters([
            'unitId' => $this->unitId->toInt(),
            'isEditable' => $this->isEditable,
        ]);
    }

    protected function hasAccessToGroup(Group $group): bool
    {
        return array_intersect($group->getUnitIds(), $this->readableUnits) !== [];
    }

    protected function canEditGroup(Group $group): bool
    {
        return array_intersect($group->getUnitIds(), $this->editableUnits) !== [];
    }

    /** @param MassAddPerson[] $persons */
    protected function createMassAddPersonList(array $persons, int $page, ?int $unitId = null): MassAddPersonList
    {
        return MassAddPersonList::create(
            $persons,
            $page,
            $unitId,
            $this->readableUnitNames,
            $this->getRequest()->getPost('persons'),
        );
    }

    /**
     * Loads the e-mails here, so skautIS is asked only for the people shown. Each person costs two calls, so
     * a submitted form loads only the selected ones; the others are loaded in beforeRender(), if it is shown again.
     */
    protected function addPersonsToMassAddForm(MassAddForm $form, MassAddPersonList $list): void
    {
        $postedPersons = $this->getRequest()->getPost('persons');
        $personIds = [];

        foreach ($list->persons as $person) {
            if (! is_array($postedPersons) || ! empty($postedPersons[MassAddForm::getPersonContainerName($person->id)]['selected'])) {
                $personIds[] = $person->id;
            } else {
                $this->personsWithoutEmails[$person->id] = $form;
            }
        }

        $emails = $personIds === [] ? [] : $this->queryBus->handle(new EmailsByMemberQuery($personIds));

        foreach ($list->persons as $person) {
            $form->addPerson(
                $person->id,
                $emails[$person->id] ?? [],
                $person->name,
                $person->amount,
                $person->note,
                $person->variableSymbol,
                $person->dueDate,
            );
        }
    }

    private function loadMissingPersonEmails(): void
    {
        if ($this->personsWithoutEmails === []) {
            return;
        }

        $emails = $this->queryBus->handle(new EmailsByMemberQuery(array_keys($this->personsWithoutEmails)));

        foreach ($this->personsWithoutEmails as $personId => $form) {
            $form->setPersonEmails($personId, $emails[$personId] ?? []);
        }

        $this->personsWithoutEmails = [];
    }

    protected function createMassAddPersonFromParticipant(Participant $participant): MassAddPerson
    {
        return new MassAddPerson(
            $participant->getPersonId(),
            $participant->getDisplayName(),
            $participant->getUnitId(),
            $participant->getUnit() !== '' ? $participant->getUnit() : $participant->getUnitRegistrationNumber(),
            $participant->getPayment()->isZero() ? null : $participant->getPayment(),
        );
    }

    /** @return int[] */
    protected function getEditableUnits(): array
    {
        return $this->editableUnits;
    }
}
