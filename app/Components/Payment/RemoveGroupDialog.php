<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Components\Dialog;
use App\Model\Common\Services\CommandBus;
use App\Model\Payment\Commands\Group\RemoveGroup;
use App\Model\Payment\PaymentService;
use Component\Forms\BaseForm;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;

final class RemoveGroupDialog extends Dialog
{
    public function __construct(
        private int $groupId,
        private bool $isAllowed,
        private CommandBus $commandBus,
        private PaymentService $paymentService,
    ) {
    }

    public function open(): void
    {
        $this->opened = true;
        $this->redrawControl();
    }

    protected function beforeRender(): void
    {
        parent::beforeRender();

        $group = $this->paymentService->getGroup($this->groupId);

        if ($group === null) {
            throw new BadRequestException('Skupina plateb neexistuje');
        }

        $this->template->setFile(__DIR__.'/templates/RemoveGroupDialog.latte');
        $this->template->setParameters(['groupName' => $group->getName()]);
    }

    protected function createComponentForm(): BaseForm
    {
        $form = new BaseForm();

        $form->addSubmit('delete', 'Smazat')
            ->setHtmlAttribute('class', 'ajax btn btn-danger');

        $form->onSuccess[] = function (): void {
            if (! $this->isAllowed) {
                throw new BadRequestException('Nemáte oprávnění smazat tuto skupinu', IResponse::S403_Forbidden);
            }

            $this->commandBus->handle(new RemoveGroup($this->groupId));

            // The group page is gone after delete; the list is the page the user can still open.
            $this->getPresenter()->flashMessage('Skupina plateb byla odstraněna', 'success');
            $this->getPresenter()->redirect(':Payments:GroupList:default');
        };

        return $form;
    }
}
