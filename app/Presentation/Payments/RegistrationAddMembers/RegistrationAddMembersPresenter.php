<?php

declare(strict_types=1);

namespace App\Presentation\Payments\RegistrationAddMembers;

use App\Components\Factories\Payment\IMassAddFormFactory;
use App\Components\Payment\MassAddForm;
use App\Components\Payment\MassAddPerson;
use App\Model\Payment\PaymentService;
use App\Model\Utils\MoneyFactory;
use App\Presentation\Payments\PaymentsBasePresenter as BasePresenter;
use InvalidArgumentException;
use LogicException;

use function array_keys;
use function intdiv;

final class RegistrationAddMembersPresenter extends BasePresenter
{
    private int $id;

    /** @var string[] */
    protected array $readUnits;

    private const STS_PRICE = 200;

    public function __construct(private IMassAddFormFactory $massAddFormFactory, private PaymentService $model)
    {
        parent::__construct();
    }

    protected function startup(): void
    {
        parent::startup();

        $this->readUnits = $this->unitService->getReadUnits($this->user);
    }

    /** @param int|null $filterUnitId only people registered in this unit */
    public function actionDefault(int $id, ?int $filterUnitId = null, int $page = 1): void
    {
        $this->id = $id;

        try {
            $registeredPersons = $this->model->getPersonsFromRegistrationWithoutPayment(array_keys($this->readUnits), $id);
        } catch (InvalidArgumentException) {
            $this->flashMessage('Neoprávněný přístup ke skupině.', 'danger');
            $this->redirect(':Payments:GroupList:');

            return;
        }

        $group = $this->model->getGroup($id);

        if ($group === null || ! $this->canEditGroup($group)) {
            $this->flashMessage('Neplatný požadavek na přidání registračních plateb', 'danger');
            $this->redirect(':Payments:GroupList:');
        }

        $form = $this['form'];
        if (! $form instanceof MassAddForm) {
            throw new LogicException('Assertion failed.');
        }

        $persons = [];
        foreach ($registeredPersons as $p) {
            $totalAmount = MoneyFactory::fromFloat((float) $p['AmountTotal']);
            if ($totalAmount->isZero()) {
                continue;
            }

            $stsCount = intdiv((int) $p['AmountServices'], self::STS_PRICE);

            $persons[] = new MassAddPerson(
                $p['ID_Person'],
                $p['Person'],
                isset($p['ID_Unit']) ? (int) $p['ID_Unit'] : null,
                (string) ($p['Unit'] ?? ''),
                $totalAmount,
                $stsCount !== 0 ? $stsCount.'x STS' : '',
            );
        }

        $list = $this->createMassAddPersonList($persons, $page, $filterUnitId);
        $this->addPersonsToMassAddForm($form, $list);

        $this->template->setParameters([
            'group' => $group,
            'personList' => $list,
        ]);
    }

    protected function createComponentForm(): MassAddForm
    {
        return $this->massAddFormFactory->create($this->id);
    }
}
