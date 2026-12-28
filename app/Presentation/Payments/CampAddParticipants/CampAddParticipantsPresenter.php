<?php

declare(strict_types=1);

namespace App\Presentation\Payments\CampAddParticipants;

use App\Components\Factories\Payment\IMassAddFormFactory;
use App\Components\Payment\MassAddForm;
use App\Components\Payment\MassAddPerson;
use App\Model\Cashbook\ReadModel\Queries\CampParticipantListQuery;
use App\Model\DTO\Participant\Participant;
use App\Model\DTO\Payment\Group;
use App\Model\Event\Exception\CampInvitationNotFound;
use App\Model\Event\SkautisCampId;
use App\Model\Payment\PaymentService;
use App\Model\Utils\MoneyFactory;
use App\Presentation\Payments\PaymentsBasePresenter as BasePresenter;
use LogicException;

use function array_filter;
use function in_array;

final class CampAddParticipantsPresenter extends BasePresenter
{
    private Group $group;

    public function __construct(private PaymentService $model, private IMassAddFormFactory $formFactory)
    {
        parent::__construct();
    }

    /** @param int|null $filterUnitId only participants of this unit */
    public function actionDefault(int $id, ?int $filterUnitId = null, int $page = 1): void
    {
        $group = $this->model->getGroup($id);

        if ($group === null || ! $this->canEditGroup($group)) {
            $this->flashMessage('Neoprávněný přístup ke skupině.', 'danger');
            $this->redirect(':Payments:GroupList:');
        }

        if ($group->getSkautisId() === null) {
            $this->flashMessage('Neplatné propojení skupiny plateb s táborem.', 'warning');
            $this->redirect(':Payments:Dashboard:');
        }

        $this->group = $group;
        $participants = $this->queryBus->handle(
            new CampParticipantListQuery(new SkautisCampId($group->getSkautisId())),
        );

        $participantPaymentDetails = [];
        try {
            $participantPaymentDetails = $this->model->getParticipantPaymentDetails(new SkautisCampId((int) $this->group->getSkautisId()));
        } catch (CampInvitationNotFound) {
            $this->flashMessage('Nelze načíst data z e-přihlášek. E-přihláška není aktivní, nebo nemáte oprávnění.', 'warning');
        }

        $form = $this['massAddForm'];
        if (! $form instanceof MassAddForm) {
            throw new LogicException('Assertion failed.');
        }

        $personsWithPayment = $this->model->getPersonsWithActivePayment($this->group->getId());

        $participantsWithoutPayment = array_filter(
            $participants,
            fn (Participant $p) => ! in_array($p->getPersonId(), $personsWithPayment, true),
        );

        $persons = [];
        foreach ($participantsWithoutPayment as $p) {
            $person = $this->createMassAddPersonFromParticipant($p);
            $participantPaymentDetail = $participantPaymentDetails[$p->getPersonId()] ?? null;
            if ($participantPaymentDetail === null) {
                $persons[] = $person;

                continue;
            }

            $amount = $person->amount ?? MoneyFactory::fromDecimal((string) $participantPaymentDetail->getPrice());
            $persons[] = new MassAddPerson(
                $person->id,
                $person->name,
                $person->unitId,
                $person->unitName,
                $amount->isZero() ? null : $amount,
                $participantPaymentDetail->getPaymentNote() ?? '',
                $participantPaymentDetail->getVariableSymbol() ?? '',
                $participantPaymentDetail->getPaymentTerm(),
            );
        }

        $list = $this->createMassAddPersonList($persons, $page, $filterUnitId);
        $this->addPersonsToMassAddForm($form, $list);

        $this->template->setParameters([
            'group' => $group,
            'personList' => $list,
        ]);
    }

    protected function createComponentMassAddForm(): MassAddForm
    {
        return $this->formFactory->create($this->group->getId());
    }
}
