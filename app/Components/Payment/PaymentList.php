<?php

declare(strict_types=1);

namespace App\Components\Payment;

use App\Components\BaseControl;
use App\Components\DataGrid;
use App\Components\Grids\DtoListDataSource;
use App\Components\Grids\GridFactory;
use App\Helpers\AccountancyHelpers;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Payment\Payment;
use App\Model\Payment\EmailType;
use App\Model\Payment\Mailing\PaymentEmailQueue;
use App\Model\Payment\Payment\State;
use App\Model\Payment\PaymentClosed;
use App\Model\Payment\PaymentNotFound;
use App\Model\Payment\PaymentReminderNotAllowed;
use App\Model\Payment\PaymentService;
use App\Model\Payment\ReadModel\Queries\GroupEmailQuery;
use App\Model\Payment\ReadModel\Queries\PaymentListQuery;
use App\Utils\CzechStringComparator;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;

use function array_flip;
use function array_intersect;
use function array_map;
use function array_reverse;
use function array_values;
use function usort;

final class PaymentList extends BaseControl
{
    public const CLOSED_GROUP_MESSAGE = 'Skupina je uzavřená. Pro úpravy ji znovu otevřete.';

    /**
     * @method void                    onChange()
     * @var    array<callable(): void>
     */
    public array $onChange = [];

    /**
     * @method void                                   onSendPaymentInfoRequested(array $paymentIds)
     * @var    array<callable(array<int, int>): void>
     */
    public array $onSendPaymentInfoRequested = [];

    /**
     * @method void                                   onBulkEmailRecipientsEditRequested(array $paymentIds)
     * @var    array<callable(array<int, int>): void>
     */
    public array $onBulkEmailRecipientsEditRequested = [];

    private const STATE_ORDER = [
        State::PREPARING,
        State::COMPLETED,
        State::CANCELED,
    ];

    public function __construct(private PaymentService $model, private PaymentEmailQueue $emailQueue, private int $groupId, private bool $isEditable, private bool $isGroupOpen, private QueryBus $queryBus, private GridFactory $gridFactory)
    {
    }

    /** @var Payment[]|null */
    private ?array $payments = null;

    /** @param Payment[] $payments */
    public function setPayments(array $payments): void
    {
        $this->payments = $payments;
    }

    public function render(): void
    {
        $this->template->setFile(__DIR__.'/templates/PaymentList.latte');
        $this->template->render();
    }

    protected function createComponentGrid(): DataGrid
    {
        $email = $this->queryBus->handle(new GroupEmailQuery($this->groupId, EmailType::get(EmailType::PAYMENT_REMINDER)));
        $group = $this->model->getGroup($this->groupId);
        $grid = $this->gridFactory->createSimpleGrid(
            __DIR__.'/templates/PaymentList.grid.latte',
            [
                'isEditable' => $this->isEditable,
                'isGroupOpen' => $this->isGroupOpen,
                'lockedHint' => self::CLOSED_GROUP_MESSAGE,
                'isReminderSendActive' => $email !== null && $email->isEnabled(),
                'hasEmailSender' => $group?->getOAuthId() !== null,
                'bankAccountId' => $group?->getBankAccountId(),
            ],
        );
        $grid->setRememberState(false, true);
        $grid->setColumnsHideable();

        $grid->addGroupButtonAction('Odeslat email')
            ->setAttribute('data-busy-text', 'Zařazuji e-maily k odeslání…')
            ->onClick[] = [$this, 'requestPaymentInfoEmail'];
        if ($this->isEditable) {
            $grid->addGroupButtonAction('Úprava e-mailů', 'btn btn-sm btn-light')->onClick[] = [$this, 'openBulkEmailRecipientsDialog'];
        }
        if ($email !== null && $email->isEnabled()) {
            $grid->addGroupButtonAction('Odeslat upomínku')
                ->setAttribute('data-busy-text', 'Zařazuji upomínky k odeslání…')
                ->onClick[] = [$this, 'sendReminder'];
        }

        $grid->addGroupButtonAction('Zaplaceno')
            ->setAttribute('data-busy-text', 'Ukládám platby…')
            ->onClick[] = [$this, 'setPay'];
        $grid->addGroupButtonAction('Zrušit')->onClick[] = [$this, 'setCancel'];

        $grid->addColumnText('name', 'Název/účel')
            ->setSortable()
            ->setSortableCallback(function (DtoListDataSource $dataSource, array $sort): DtoListDataSource {
                $data = $dataSource->getData();

                usort($data, fn (Payment $a, Payment $b) => CzechStringComparator::compare($a->getName(), $b->getName()));

                return new DtoListDataSource($sort['name'] === DataGrid::SORT_ASC ? $data : array_reverse($data));
            })
            ->getElementPrototype('td')
            ->setAttribute('class', 'w-18');

        $grid->addColumnText('recipientsString', 'E-mail')
            ->addCellAttributes(['class' => 'small'])
            ->setSortable();

        $grid->addColumnText('amount', 'Částka')
            ->setRenderer(static fn (Payment $payment): string => AccountancyHelpers::price($payment->getAmount()))
            ->setSortable();

        $grid->addColumnText('variableSymbol', 'VS')
            ->setSortable();

        $grid->addColumnText('constantSymbol', 'KS')
            ->setSortable()
            ->setDefaultHide();

        $grid->addColumnDateTime('dueDate', 'Splatnost')
            ->setSortable();

        $grid->addColumnDateTime('closedAt', 'Zaplaceno')
            ->setSortable();

        $grid->addColumnText('note', 'Poznámka')
            ->setSortable()
            ->setDefaultHide();

        $grid->addColumnText('state', 'Stav')
            ->setSortable()
            ->setSortableCallback(function (DtoListDataSource $dataSource, array $sort): DtoListDataSource {
                $statePriority = array_flip(self::STATE_ORDER);
                $data = $dataSource->getData();

                usort($data, function (Payment $a, Payment $b) use ($statePriority): int {
                    return $statePriority[$a->getState()->toString()] <=> $statePriority[$b->getState()->toString()];
                });

                return new DtoListDataSource($sort['state'] === DataGrid::SORT_ASC ? $data : array_reverse($data));
            });

        $grid->addColumnText('actions', 'Akce');

        $grid->setDataSource(new DtoListDataSource(
            $this->payments ?? $this->queryBus->handle(new PaymentListQuery($this->groupId)),
        ));

        $grid->setDefaultSort(['state' => DataGrid::SORT_ASC]);

        return $grid;
    }

    public function handleSend(int $pid): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        $payment = $this->editablePaymentIds([$pid]) === [] ? null : $this->model->findPayment($pid);

        if ($payment === null) {
            $this->getPresenter()->flashMessage('Zadaná platba neexistuje', 'danger');
            $this->finishMutation();

            return;
        }

        if (empty($payment->getEmailRecipients())) {
            $this->getPresenter()->flashMessage('email nejde odeslat, osoba nemá vyplněný žádný email pro doručení', 'warning');
            $this->finishMutation();

            return;
        }

        $this->requestPaymentInfoEmail([$pid]);
    }

    public function handleSendReminder(int $pid): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        $payment = $this->editablePaymentIds([$pid]) === [] ? null : $this->model->findPayment($pid);

        if ($payment === null) {
            $this->getPresenter()->flashMessage('Zadaná platba neexistuje', 'danger');
            $this->finishMutation();

            return;
        }

        if (empty($payment->getEmailRecipients())) {
            $this->getPresenter()->flashMessage('Platba nemá vyplněný e-mail', 'danger');
            $this->finishMutation();

            return;
        }

        if (! $payment->canSendReminder()) {
            $this->getPresenter()->flashMessage(PaymentReminderNotAllowed::withName($payment->getName())->getMessage(), 'warning');
            $this->finishMutation();

            return;
        }

        $this->sendReminder([$pid]);
    }

    public function handleComplete(int $pid): void
    {
        $this->setPay([$pid]);
    }

    public function handleCancel(int $pid): void
    {
        $this->setCancel([$pid]);
    }

    /** @param array<int,int> $ids */
    public function requestPaymentInfoEmail(array $ids): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        $this->onSendPaymentInfoRequested($this->editablePaymentIds($ids));
    }

    /** @param array<int,int> $ids */
    public function openBulkEmailRecipientsDialog(array $ids): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        $this->onBulkEmailRecipientsEditRequested($this->editablePaymentIds($ids));
    }

    /**
     * Reminders wait in the queue (PaymentEmailQueue), payments that cannot get one now are left out.
     *
     * @param array<int,int> $ids
     */
    public function sendReminder(array $ids): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        $type = EmailType::get(EmailType::PAYMENT_REMINDER);
        $dispatch = $this->emailQueue->send($this->groupId, $type, $this->editablePaymentIds($ids));

        foreach (PaymentEmailMessages::forDispatch($dispatch, $type) as [$message, $flashType]) {
            $this->getPresenter()->flashMessage($message, $flashType);
        }

        $this->finishMutation();
    }

    /** @param array<int,int> $ids */
    public function setPay(array $ids): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        foreach ($this->editablePaymentIds($ids) as $id) {
            try {
                $this->model->completePayment($id);
                $this->flashMessage('Platba byla zaplacena.');
            } catch (PaymentClosed $e) {
                $this->flashMessage($e->getMessage(), 'warning');
            }
        }

        $this->finishMutation();
    }

    /** @param array<int,int> $ids */
    public function setCancel(array $ids): void
    {
        if ($this->refuseClosedGroup()) {
            return;
        }

        foreach ($this->editablePaymentIds($ids) as $id) {
            try {
                $this->model->cancelPayment($id);
                $this->flashMessage('Platba byla uzavřena');
            } catch (PaymentNotFound) {
                $this->flashMessage('Platba nenalezena!', 'danger');
            } catch (PaymentClosed $e) {
                $this->flashMessage($e->getMessage(), 'warning');
            }
        }

        $this->finishMutation();
    }

    /**
     * Payment IDs come from the request (row links and grid group actions), so only payments of this
     * group are kept, and nothing happens without the right to edit the group.
     *
     * @param array<int|string, int|string> $ids
     *
     * @return list<int>
     */
    private function editablePaymentIds(array $ids): array
    {
        if (! $this->isEditable) {
            throw new BadRequestException('Nemáte oprávnění upravovat platby této skupiny.', IResponse::S403_Forbidden);
        }

        $groupPaymentIds = array_map(
            static fn (Payment $payment): int => $payment->getId(),
            $this->payments ?? $this->queryBus->handle(new PaymentListQuery($this->groupId)),
        );

        return array_values(array_intersect(array_map('intval', $ids), $groupPaymentIds));
    }

    /** Payments of a closed group stay unchanged; the user is told why instead of nothing happening. */
    private function refuseClosedGroup(): bool
    {
        if ($this->isGroupOpen) {
            return false;
        }

        $this->getPresenter()->flashMessage(self::CLOSED_GROUP_MESSAGE, 'warning');
        $this->finishMutation();

        return true;
    }

    private function finishMutation(): void
    {
        if ($this->getPresenter()->isAjax()) {
            $this->onChange();

            return;
        }

        $this->getPresenter()->redirect('this');
    }
}
