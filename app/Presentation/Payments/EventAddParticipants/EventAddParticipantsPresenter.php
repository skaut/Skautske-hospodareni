<?php

declare(strict_types=1);

namespace App\Presentation\Payments\EventAddParticipants;

use App\Components\Factories\Payment\IMassAddFormFactory;
use App\Components\Payment\MassAddForm;
use App\Model\Payment\PaymentService;
use App\Model\Payment\ReadModel\Queries\EventParticipantsWithoutPaymentQuery;
use App\Presentation\Payments\PaymentsBasePresenter as BasePresenter;
use LogicException;

use function array_map;

final class EventAddParticipantsPresenter extends BasePresenter
{
    private int $groupId;

    public function __construct(private PaymentService $model, private IMassAddFormFactory $formFactory)
    {
        parent::__construct();
    }

    /**
     * @param int      $id           ID of payment group
     * @param int|null $filterUnitId only participants of this unit
     */
    public function actionDefault(int $id, ?int $filterUnitId = null, int $page = 1): void
    {
        $group = $this->model->getGroup($id);

        if ($group === null || ! $this->canEditGroup($group)) {
            $this->flashMessage('Neoprávněný přístup ke skupině.', 'danger');
            $this->redirect(':Payments:GroupList:');
        }

        $this->groupId = $id;
        $participants = $this->queryBus->handle(new EventParticipantsWithoutPaymentQuery($id));

        $form = $this['massAddForm'];
        if (! $form instanceof MassAddForm) {
            throw new LogicException('Assertion failed.');
        }

        $list = $this->createMassAddPersonList(
            array_map($this->createMassAddPersonFromParticipant(...), $participants),
            $page,
            $filterUnitId,
        );
        $this->addPersonsToMassAddForm($form, $list);

        $this->template->setParameters([
            'group' => $group,
            'personList' => $list,
        ]);
    }

    protected function createComponentMassAddForm(): MassAddForm
    {
        return $this->formFactory->create($this->groupId);
    }
}
