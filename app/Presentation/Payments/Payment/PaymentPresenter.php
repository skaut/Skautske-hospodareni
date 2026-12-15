<?php

declare(strict_types=1);

namespace App\Presentation\Payments\Payment;

use App\Components\DataGrid;
use App\Components\Factories\Payment\IBulkEmailRecipientsDialogFactory;
use App\Components\Factories\Payment\IEmailButtonFactory;
use App\Components\Factories\Payment\IGroupUnitControlFactory;
use App\Components\Factories\Payment\IImportDialogFactory;
use App\Components\Factories\Payment\IMassAddFormFactory;
use App\Components\Factories\Payment\IPairButtonFactory;
use App\Components\Factories\Payment\IPaymentDialogFactory;
use App\Components\Factories\Payment\IPaymentInfoEmailDialogFactory;
use App\Components\Factories\Payment\IPaymentListFactory;
use App\Components\Factories\Payment\IPaymentNoteDialogFactory;
use App\Components\Factories\Payment\IRemoveGroupDialogFactory;
use App\Components\Factories\Payment\ISplitPaymentDialogFactory;
use App\Components\Factories\TaskQueue\ITaskQueueStatusFactory;
use App\Components\Payment\BankAccountDetail\BankAccountDetail;
use App\Components\Payment\BankAccountDetail\BankAccountDetailViewFactory;
use App\Components\Payment\BankAccountDetail\BankAccountManualPairingOutcome;
use App\Components\Payment\BankAccountDetail\BankAccountManualPairingService;
use App\Components\Payment\BulkEmailRecipientsDialog;
use App\Components\Payment\EmailButton;
use App\Components\Payment\GroupProgress;
use App\Components\Payment\GroupUnitControl;
use App\Components\Payment\ImportDialog;
use App\Components\Payment\MassAddForm;
use App\Components\Payment\PairButton;
use App\Components\Payment\PaymentDialog;
use App\Components\Payment\PaymentEmailMessages;
use App\Components\Payment\PaymentInfoEmailDialog;
use App\Components\Payment\PaymentList;
use App\Components\Payment\PaymentNoteDialog;
use App\Components\Payment\RemoveGroupDialog;
use App\Components\Payment\SplitPaymentDialog;
use App\Components\TaskQueue\TaskQueueStatus;
use App\Http\ExcelResponse;
use App\Model\Bank\BankTransactionAmountMismatch;
use App\Model\Bank\BankTransactionPairingNotAllowed;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Cron\ReadModel\Queries\CronJobsQuery;
use App\Model\Cron\Services\CronJobRegistry;
use App\Model\DTO\Payment\BankAccount as PaymentBankAccount;
use App\Model\DTO\Payment\Group as PaymentGroup;
use App\Model\DTO\Payment\Payment;
use App\Model\DTO\Payment\Person;
use App\Model\Excel\ExcelService;
use App\Model\Google\ReadModel\Queries\BrokenSenderAccountsQuery;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\Group as PaymentGroupEntity;
use App\Model\Payment\GroupNotFound;
use App\Model\Payment\InvalidVariableSymbol;
use App\Model\Payment\Payment\State;
use App\Model\Payment\PaymentService;
use App\Model\Payment\ReadModel\Queries\MembersWithoutPaymentInGroupQuery;
use App\Model\Payment\ReadModel\Queries\PaymentListQuery;
use App\Model\TaskQueue\ReadModel\Queries\CountWaitingTasksQuery;
use App\Model\TaskQueue\TaskScope;
use App\Model\Unit\UnitService;
use App\Model\User\Manager\PaymentGroupVisitManager;
use App\Presentation\Payments\PaymentsBasePresenter;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nette\Application\Attributes\Persistent;
use Nette\Utils\Strings;
use PhpOffice\PhpSpreadsheet\Exception;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Skautis\Wsdl\PermissionException;

use function array_filter;
use function count;
use function date;
use function explode;
use function in_array;
use function sprintf;
use function strtolower;
use function substr;

final class PaymentPresenter extends PaymentsBasePresenter
{
    /** Dialogs that change payments; every signal of theirs and of their forms is refused for a closed group. */
    private const CLOSED_GROUP_COMPONENTS = [
        'paymentDialog',
        'importDialog',
        'splitPaymentDialog',
        'paymentInfoEmailDialog',
        'bulkEmailRecipientsDialog',
    ];

    /** Presenter signals that change payments, in lower case; refused for a closed group. */
    private const CLOSED_GROUP_SIGNALS = ['generatevs'];

    #[Persistent]
    public int $id = 0;

    #[Persistent]
    public bool $directMemberOnly = true;

    #[Persistent]
    public bool $bankAccountTransactionsLoaded = false;

    #[Persistent]
    public ?int $bankAccountPaymentId = null;

    /** @var string[] */
    protected array $readUnits;

    /** @var Payment[] */
    protected array $payments = [];

    private ?BankAccountDetail $bankAccountDetail = null;

    private ?PaymentBankAccount $bankAccount = null;

    private PaymentGroup $group;

    public function __construct(
        private PaymentService $model,
        protected UnitService $unitService,
        private ExcelService $excelService,
        private IMassAddFormFactory $massAddFormFactory,
        private IPairButtonFactory $pairButtonFactory,
        private IEmailButtonFactory $emailButtonFactory,
        private IBulkEmailRecipientsDialogFactory $bulkEmailRecipientsDialogFactory,
        private IGroupUnitControlFactory $unitControlFactory,
        private IRemoveGroupDialogFactory $removeGroupDialogFactory,
        private IPaymentDialogFactory $paymentDialogFactory,
        private IPaymentInfoEmailDialogFactory $paymentInfoEmailDialogFactory,
        private IImportDialogFactory $importDialogFactory,
        private IPaymentNoteDialogFactory $paymentNoteDialogFactory,
        private IPaymentListFactory $paymentListFactory,
        private ISplitPaymentDialogFactory $splitPaymentDialogFactory,
        private PaymentGroupVisitManager $paymentGroupVisitManager,
        private BankAccountService $bankAccounts,
        private BankAccountDetailViewFactory $bankAccountDetailViewFactory,
        private BankAccountManualPairingService $bankAccountManualPairingService,
        private ITaskQueueStatusFactory $taskQueueStatusFactory,
    ) {
        parent::__construct();
    }

    protected function startup(): void
    {
        parent::startup();

        $this->readUnits = $this->unitService->getReadUnits($this->user);

        // Every action, signal and component of this presenter works with the group from the URL,
        // so its edit rights are checked once here, before any signal can run.
        $group = $this->model->getGroup($this->id);
        if ($group === null || ! $this->canEditGroup($group)) {
            $this->denyAccess('Nemáte oprávnění pracovat s touto platební skupinou.');
        }

        $this->group = $group;
        $this->isEditable = true;

        if ($group->getState() !== PaymentGroupEntity::STATE_OPEN && $this->isClosedGroupChange()) {
            $this->flashMessage(PaymentList::CLOSED_GROUP_MESSAGE, 'warning');
            $this->redirect('default', ['id' => $group->getId()]);
        }
    }

    /**
     * Dialogs and actions that change payments are not rendered for a closed group (default.latte, PaymentList.grid.latte),
     * so a request to them, for example from an old tab, is refused in startup().
     */
    private function isClosedGroupChange(): bool
    {
        [$receiver, $signal] = $this->getSignal() ?? ['', ''];

        // Component names are case-sensitive, but Nette finds handle<Signal>() methods case-insensitively.
        return in_array(explode('-', $receiver)[0], self::CLOSED_GROUP_COMPONENTS, true)
            || ($receiver === '' && in_array(strtolower($signal), self::CLOSED_GROUP_SIGNALS, true))
            || $this->getAction() === 'pairTransactionToPayment';
    }

    public function actionDefault(int $id): void
    {
        $group = $this->group;

        $this['pairButton']->setGroups([$id]);

        $this->paymentGroupVisitManager->markVisited((int) $this->getUser()->getId(), $id);

        try {
            $nextVS = $this->model->getNextVS($group->getId());
        } catch (InvalidVariableSymbol $exception) {
            $this->flashMessage('Nelze vygenerovat následující VS: \''.$exception->getInvalidValue().'\'', 'danger');
            $nextVS = null;
        }

        $this->payments = $this->getPaymentsForGroup($id);
        if ($this->bankAccountTransactionsLoaded) {
            $this->refreshBankAccountTransactions($group);
        } else {
            $this->publishBankAccountTemplateParameters($group);
        }

        $cronJobs = $this->queryBus->handle(new CronJobsQuery(new DateTimeImmutable()));
        $oAuthId = $group->getOAuthId();

        $this->template->setParameters([
            'group' => $group,
            // A sender Google refuses: nothing can be sent until someone connects it again.
            'brokenSender' => $oAuthId === null ? null : ($this->queryBus->handle(new BrokenSenderAccountsQuery([$oAuthId]))[0] ?? null),
            'nextVS' => $nextVS,
            'payments' => $this->payments,
            'summarize' => $this->model->getGroupSummaries([$id])[$id],
            'now' => new DateTimeImmutable(),
            'notSentPaymentsCount' => $this->countNotSentPayments($this->payments),
            'paymentPairingJob' => $this->isPairedByCron($group) ? $cronJobs[CronJobRegistry::PAYMENT_PAIRING] ?? null : null,
            // Mirrors Group::sendsAutomaticReminders(); a missing sender is shown instead of hiding the setting.
            'automaticRemindersJob' => $group->hasAutomaticRemindersEnabled() && $group->getState() === PaymentGroupEntity::STATE_OPEN
                ? $cronJobs[CronJobRegistry::PAYMENT_REMINDERS] ?? null
                : null,
        ]);
    }

    public function actionPairTransactionToPayment(int $id, int $accountId, string $transactionKey, ?int $paymentId = null): void
    {
        $group = $this->group;

        if ($group->getBankAccountId() !== $accountId) {
            $this->flashMessage('Bankovní transakce nepatří k účtu této platební skupiny.', 'danger');
            $this->finishManualPairingRequest($group);

            return;
        }

        if ($paymentId === null) {
            $this->flashMessage('Pro ruční párování chybí cílová platba.', 'danger');
            $this->finishManualPairingRequest($group);

            return;
        }

        try {
            $outcome = $this->bankAccountManualPairingService->pairTransactionToPayment(
                $accountId,
                $transactionKey,
                $paymentId,
                [$id],
                $this->userService->getUserDetail()->Person,
            );
            $this->flashManualPairingOutcome($outcome);
        } catch (BankTransactionAmountMismatch|BankTransactionPairingNotAllowed|InvalidArgumentException $exception) {
            $this->flashMessage($exception->getMessage(), 'danger');
        }

        $this->finishManualPairingRequest($group);
    }

    public function handleLoadBankAccountTransactions(?int $paymentId = null): void
    {
        $group = $this->group;

        if ($group->getBankAccountId() === null) {
            $this->flashMessage('Platební skupina nemá připojený bankovní účet.', 'warning');

            if ($this->isAjax()) {
                $this->redrawControl('flash');
            } else {
                $this->redirect('default', ['id' => $group->getId()]);
            }

            return;
        }

        $this->bankAccountTransactionsLoaded = true;
        $this->bankAccountPaymentId = $paymentId;
        $this->refreshBankAccountTransactions($group);

        if (! $this->isAjax()) {
            $this->redirect('default', ['id' => $group->getId()]);
        }

        $this->redrawControl('bankAccountTransactions');
        $this->redrawControl('bankAccountTransactionsToggle');
        $this->publishBankAccountTransactionsUrl();
    }

    public function handleHideBankAccountTransactions(): void
    {
        $group = $this->group;

        $this->bankAccountTransactionsLoaded = false;
        $this->bankAccountPaymentId = null;
        $this->bankAccount = null;
        $this->bankAccountDetail = null;
        $this->publishBankAccountTemplateParameters($group);

        if (! $this->isAjax()) {
            $this->redirect('default', ['id' => $group->getId()]);
        }

        $this->redrawControl('bankAccountTransactions');
        $this->redrawControl('bankAccountTransactionsToggle');
        $this->publishBankAccountTransactionsUrl();
    }

    /** @param null $unitId - NEZBYTNÝ PRO FUNKCI VÝBĚRU JINÉ JEDNOTKY */
    public function actionMassAdd(int $id, ?int $unitId = null, bool $directMemberOnly = true): void
    {
        $group = $this->group;

        $form = $this['massAddForm'];
        $list = $this->queryBus->handle(new MembersWithoutPaymentInGroupQuery($this->unitId, $id, $this->directMemberOnly));

        foreach ($list as $p) {
            if (! $p instanceof Person) {
                throw new LogicException('Assertion failed.');
            }
            $form->addPerson($p->getId(), $p->getEmails(), $p->getName());
        }

        $this->template->setParameters([
            'unitPairs' => $this->readUnits,
            'group' => $group,
            'id' => $this->id,
            'showForm' => count($list) !== 0,
            'directMemberOnly' => $this->directMemberOnly,
        ]);
    }

    public function handleGenerateVs(): void
    {
        try {
            $nextVS = $this->model->getNextVS($this->id);
            if ($nextVS === null) {
                $this->flashMessage('Vyplňte VS libovolné platbě a další pak již budou dogenerovány způsobem +1.', 'warning');
                $this->redirect('this');
            }

            $numberOfUpdatedVS = $this->model->generateVs($this->id);
            $this->flashMessage('Počet dogenerovaných VS: '.$numberOfUpdatedVS, 'success');
            $this->redirect('this');
        } catch (InvalidVariableSymbol $exception) {
            $this->flashMessage('Nelze vygenerovat následující VS: \''.$exception->getInvalidValue().'\'', 'danger');
            $this->redirect('this');
        }
    }

    public function handleExport(): void
    {
        $group = $this->group;
        $payments = $this->getPaymentsForGroup($this->id);
        $groupName = substr(Strings::webalize($group->getName(), null, false), 0, Worksheet::SHEET_TITLE_MAXIMUM_LENGTH);

        try {
            $spreadsheet = $this->excelService->getPaymentsList($payments, $groupName);
            $this->flashMessage('Seznam plateb byl exportován');
            $this->sendResponse(new ExcelResponse(Strings::webalize($group->getName()).'-'.date('Y_n_j'), $spreadsheet));
        } catch (PermissionException $e) {
            $this->flashMessage('Nemáte oprávnění k exportu platební skupiny! ('.$e->getMessage().')', 'danger');
            $this->redirect('default');
        } catch (Exception $e) {
            $this->flashMessage('Nepodařilo se vygenerovat excel');
            $this->logger->error(sprintf('Failed to generate excel (%s: %s)', $e::class, $e->getMessage()), ['exception' => $e]);
            $this->redirect('this');
        }
    }

    // phpcs:disable Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    public function handleCloseGroup(): void
    {
        $userData = $this->userService->getUserDetail();
        $note = 'Uživatel '.$userData->Person.' uzavřel skupinu plateb dne '.date('j.n.Y H:i');

        try {
            $this->model->closeGroup($this->id, $note);
        } catch (GroupNotFound) {
        }

        $this->warnAboutWaitingEmails();
        $this->redirect('this');
    }

    /** The user decides about e-mails that still wait: let them go out, or cancel them in the panel. */
    private function warnAboutWaitingEmails(): void
    {
        $waiting = $this->queryBus->handle(new CountWaitingTasksQuery(TaskScope::paymentGroup($this->id)));

        if ($waiting > 0) {
            $this->flashMessage(PaymentEmailMessages::stillWaiting($waiting), 'warning');
        }
    }

    public function handleOpenGroup(): void
    {
        $userData = $this->userService->getUserDetail();
        $note = 'Uživatel '.$userData->Person.' otevřel skupinu plateb dne '.date('j.n.Y H:i');

        try {
            $this->model->openGroup($this->id, $note);
        } catch (GroupNotFound) {
        }

        $this->redirect('this');
    }

    /** Loads the payments again after a background batch finished; only on request, the page never reloads them itself. */
    public function handleRefreshPayments(): void
    {
        if (! $this->isAjax()) {
            $this->redirect('this');
        }

        $this->redrawPaymentAndBankAccountGrids();
    }

    public function handleOpenRemoveDialog(): void
    {
        $dialog = $this['removeGroupDialog'];
        $dialog->open();
    }

    protected function createComponentPaymentDialog(): PaymentDialog
    {
        $dialog = $this->paymentDialogFactory->create($this->id);

        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentGrid();
        };

        return $dialog;
    }

    protected function createComponentImportDialog(): ImportDialog
    {
        $dialog = $this->importDialogFactory->create($this->id);
        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentGrid();
        };

        return $dialog;
    }

    protected function createComponentPaymentNoteDialog(): PaymentNoteDialog
    {
        $dialog = $this->paymentNoteDialogFactory->create($this->id);

        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentGrid();
        };

        return $dialog;
    }

    protected function createComponentPaymentList(): PaymentList
    {
        $paymentList = $this->paymentListFactory->create($this->id, $this->isEditable, $this->group->getState() === PaymentGroupEntity::STATE_OPEN);
        $paymentList->setPayments($this->payments);
        $paymentList->onChange[] = function (): void {
            $this->redrawPaymentAndBankAccountGrids();
        };
        $paymentList->onSendPaymentInfoRequested[] = function (array $paymentIds): void {
            $this['paymentInfoEmailDialog']->send($paymentIds);
        };
        $paymentList->onBulkEmailRecipientsEditRequested[] = function (array $paymentIds): void {
            $this['bulkEmailRecipientsDialog']->open($paymentIds);
        };

        return $paymentList;
    }

    protected function createComponentBankAccountTransactionsGrid(): DataGrid
    {
        return $this->bankAccountDetailViewFactory->createTransactionsGrid(
            $this->bankAccountDetail->transactionRows ?? [],
            true,
            true,
        );
    }

    protected function createComponentSplitPaymentDialog(): SplitPaymentDialog
    {
        $dialog = $this->splitPaymentDialogFactory->create($this->id);
        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentGrid();
        };

        return $dialog;
    }

    protected function createComponentTaskQueueStatus(): TaskQueueStatus
    {
        // The scope is the group checked in startup(), so the panel never shows batches of another group.
        $status = $this->taskQueueStatusFactory->create(TaskScope::paymentGroup($this->id), $this->isEditable);
        $status->setFinishedAction('Načíst aktuální seznam plateb', $this->link('refreshPayments!'));
        // The panel refreshes from its own address, so the poll never runs the action of this page.
        $status->setRefreshLink(fn (string $followed): string => $this->link('TaskQueueStatus:default', ['id' => $this->id, 'followed' => $followed]));

        return $status;
    }

    protected function createComponentPairButton(): PairButton
    {
        $pairButton = $this->pairButtonFactory->create();
        $pairButton->enableAjax();
        $pairButton->onSuccess[] = function (): void {
            $this->redrawPaymentAndBankAccountGrids();
        };

        return $pairButton;
    }

    protected function createComponentEmailButton(): EmailButton
    {
        $emailButton = $this->emailButtonFactory->create($this->isEditable, $this->payments, $this->group);
        $emailButton->onSendPaymentInfoRequested[] = function (array $paymentIds): void {
            $this['paymentInfoEmailDialog']->send($paymentIds);
        };

        return $emailButton;
    }

    protected function createComponentPaymentInfoEmailDialog(): PaymentInfoEmailDialog
    {
        $dialog = $this->paymentInfoEmailDialogFactory->create($this->id);
        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentAndBankAccountGrids();
        };

        return $dialog;
    }

    protected function createComponentBulkEmailRecipientsDialog(): BulkEmailRecipientsDialog
    {
        $dialog = $this->bulkEmailRecipientsDialogFactory->create($this->id);
        $dialog->onSuccess[] = function (): void {
            $this->redrawPaymentGrid();
            $this->redrawControl('flash');
        };

        return $dialog;
    }

    protected function createComponentMassAddForm(): MassAddForm
    {
        return $this->massAddFormFactory->create($this->id);
    }

    protected function createComponentUnit(): GroupUnitControl
    {
        return $this->unitControlFactory->create($this->id);
    }

    protected function createComponentRemoveGroupDialog(): RemoveGroupDialog
    {
        return $this->removeGroupDialogFactory->create($this->id, $this->isEditable);
    }

    protected function createComponentProgress(): GroupProgress
    {
        return new GroupProgress($this->model->getGroupSummaries([$this->id])[$this->id]);
    }

    /** @return Payment[] */
    private function getPaymentsForGroup(int $groupId): array
    {
        try {
            return $this->queryBus->handle(new PaymentListQuery($groupId));
        } catch (InvalidVariableSymbol $exception) {
            $this->flashMessage(
                'Některá platba má neplatný variabilní symbol: '.$exception->getInvalidValue().'. Platby nelze zobrazit.',
                'warning',
            );

            return [];
        }
    }

    private function redrawPaymentGrid(): void
    {
        $this->payments = $this->getPaymentsForGroup($this->id);
        $paymentList = $this['paymentList'];
        if (! $paymentList instanceof PaymentList) {
            throw new LogicException('Assertion failed.');
        }
        $paymentList->setPayments($this->payments);
        $this->redrawControl('grid');
        $this->redrawControl('groupProgress');
    }

    private function redrawPaymentAndBankAccountGrids(): void
    {
        $this->redrawPaymentGrid();

        if ($this->bankAccountTransactionsLoaded) {
            $group = $this->model->getGroup($this->id);
            if ($group !== null) {
                $this->refreshBankAccountTransactions($group);
                $this->redrawControl('bankAccountTransactions');
            }
        }

        $this->redrawControl('flash');
        // Changes of payments may queue e-mails (confirmations, reminders), so their progress shows right away.
        $this['taskQueueStatus']->follow();
        $this->publishBankAccountTransactionsUrl();
    }

    private function finishManualPairingRequest(PaymentGroup $group): void
    {
        $this->bankAccountTransactionsLoaded = true;

        if (! $this->isAjax()) {
            $this->redirect('default', ['id' => $group->getId()]);
        }

        // Překreslené snippety musí odkazovat na výchozí akci. S akcí párování by filtr a další
        // ajaxové požadavky gridů mířily na /parovat a párování by se při každém z nich opakovalo.
        $this->changeAction('default');
        $this->redrawPaymentAndBankAccountGrids();
    }

    private function refreshBankAccountTransactions(PaymentGroup $group): void
    {
        $this->bankAccount = null;
        $this->bankAccountDetail = null;

        $bankAccountId = $group->getBankAccountId();
        if ($bankAccountId !== null) {
            $this->bankAccount = $this->bankAccounts->find($bankAccountId);
            $this->bankAccountDetail = $this->bankAccount === null
                ? new BankAccountDetail(null, [], errorMessage: 'Připojený bankovní účet již neexistuje.')
                : $this->bankAccountDetailViewFactory->createForPaymentGroup(
                    $this->bankAccount->getId(),
                    $group->getId(),
                    $group->getName(),
                    $this->bankAccountPaymentId,
                );
        }

        $this->publishBankAccountTemplateParameters($group);
    }

    /** Mirrors BankService::pairAutomaticGroups(): the cron pairs only open groups on a FIO account. */
    private function isPairedByCron(PaymentGroup $group): bool
    {
        $bankAccountId = $group->getBankAccountId();

        return $group->isAutomaticPairingEnabled()
            && $group->getState() === PaymentGroupEntity::STATE_OPEN
            && $bankAccountId !== null
            && $this->bankAccounts->find($bankAccountId)?->getTransactionSource() === BankTransactionSource::FIO;
    }

    private function publishBankAccountTemplateParameters(PaymentGroup $group): void
    {
        $this->template->setParameters([
            'hasBankAccount' => $group->getBankAccountId() !== null,
            'bankAccountTransactionsLoaded' => $this->bankAccountTransactionsLoaded,
            'bankAccountPaymentId' => $this->bankAccountPaymentId,
            'bankAccount' => $this->bankAccount,
            'bankAccountDetail' => $this->bankAccountDetail,
        ]);
    }

    private function publishBankAccountTransactionsUrl(): void
    {
        if (! $this->isAjax()) {
            return;
        }

        $this->payload->url = $this->link('default', ['id' => $this->id]);
        $this->payload->postGet = true;
    }

    private function flashManualPairingOutcome(BankAccountManualPairingOutcome $outcome): void
    {
        $this->flashMessage($outcome->successMessage, 'success');
        foreach ($outcome->warnings as $warning) {
            $this->flashMessage($warning, 'warning');
        }
    }

    /** @param Payment[] $payments */
    private function countNotSentPayments(array $payments): int
    {
        return count(array_filter($payments, fn (Payment $payment) => $payment->getSentEmails() === [] && $payment->getState()->equalsValue(State::PREPARING)));
    }
}
