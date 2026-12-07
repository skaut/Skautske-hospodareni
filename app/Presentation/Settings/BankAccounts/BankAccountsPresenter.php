<?php

declare(strict_types=1);

namespace App\Presentation\Settings\BankAccounts;

use App\Components\DataGrid;
use App\Components\Factories\Payment\IBankAccountFormFactory;
use App\Components\Grids\GridFactory;
use App\Components\Payment\BankAccountDetail\BankAccountDetail;
use App\Components\Payment\BankAccountDetail\BankAccountDetailViewFactory;
use App\Components\Payment\BankAccountDetail\BankAccountManualPairingOutcome;
use App\Components\Payment\BankAccountDetail\BankAccountManualPairingService;
use App\Components\Payment\BankAccountForm;
use App\Components\Payment\GpcImportDialog;
use App\Model\Auth\Resources\InvoiceAccess;
use App\Model\Auth\Resources\Unit as UnitResource;
use App\Model\Bank\BankService;
use App\Model\Bank\BankTransactionAmountMismatch;
use App\Model\Bank\BankTransactionPairingNotAllowed;
use App\Model\Bank\Enum\BankTransactionSource;
use App\Model\Common\UnitId;
use App\Model\DTO\Payment\BankAccount;
use App\Model\Payment\BankAccount\BankAccountId;
use App\Model\Payment\BankAccountNotFound;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\ReadModel\Queries\CountGroupsWithBankAccountQuery;
use App\Model\Payment\ReadModel\Queries\GetGroupList;
use App\Model\Unit\ReadModel\Queries\SubunitListQuery;
use App\Model\Unit\Unit;
use App\Model\User\ReadModel\Queries\ActiveSkautisRoleQuery;
use App\Model\User\SkautisRole;
use App\Presentation\Settings\SettingsBasePresenter;
use InvalidArgumentException;
use Nette\Application\BadRequestException;
use Nette\Utils\Html;
use RuntimeException;

use function array_keys;
use function array_map;
use function array_reduce;

final class BankAccountsPresenter extends SettingsBasePresenter
{
    private const TRANSACTION_VIEW_INCOMING = 'incoming';
    private const TRANSACTION_VIEW_ALL = 'all';

    private ?int $id = null;

    private ?BankAccountDetail $detail = null;

    private string $transactionView = self::TRANSACTION_VIEW_INCOMING;

    public function __construct(
        private readonly IBankAccountFormFactory $formFactory,
        private readonly GridFactory $gridFactory,
        private readonly BankAccountService $accounts,
        private readonly BankAccountDetailViewFactory $detailViewFactory,
        private readonly BankAccountManualPairingService $manualPairingService,
        private readonly BankService $bankService,
    ) {
        parent::__construct();
    }

    public function handleAllowForSubunits(int $id): void
    {
        $this->assertCanEditBankAccount($id);

        try {
            $this->accounts->allowForSubunits($id);
            $this->flashMessage('Bankovní účet zpřístupněn', 'success');
        } catch (BankAccountNotFound) {
            $this->flashMessage('Bankovní účet neexistuje', 'danger');
        }

        $this->redirect('this');
    }

    public function handleDisallowForSubunits(int $id): void
    {
        $this->assertCanEditBankAccount($id);

        try {
            $this->accounts->disallowForSubunits($id);
            $this->flashMessage('Bankovní účet znepřístupněn', 'success');
        } catch (BankAccountNotFound) {
            $this->flashMessage('Bankovní účet neexistuje', 'danger');
        }

        $this->redirect('this');
    }

    public function handleRemove(int $id): void
    {
        $this->assertCanEditBankAccount($id);

        try {
            $this->accounts->removeBankAccount($id);
            $this->flashMessage('Bankovní účet byl odstraněn', 'success');
        } catch (BankAccountNotFound) {
        }

        $this->redirect('default', ['unitId' => $this->getUnitId()]);
    }

    public function handleImport(): void
    {
        if (! $this->canEdit()) {
            $this->denyAccess();
        }

        try {
            [$importedCount, $skautisCount, $existingCount] = $this->accounts->importFromSkautis($this->getCurrentUnitId()->toInt());
            $this->flashMessage(
                sprintf('Importováno %d nových účtů (Skautis vrátil %d, v DB bylo %d).', $importedCount, $skautisCount, $existingCount),
                'success',
            );
        } catch (BankAccountNotFound $e) {
            $this->flashMessage($e->getMessage(), 'warning');
        }

        $this->redirect('this');
    }

    public function actionPairTransactionToPayment(int $accountId, string $transactionKey, int $paymentId, ?string $transactionView = null): void
    {
        $this->assertCanViewBankAccount($accountId);
        $transactionView = $this->normalizeTransactionView($transactionView);

        try {
            $outcome = $this->manualPairingService->pairTransactionToPayment(
                $accountId,
                $transactionKey,
                $paymentId,
                $this->getEditableGroupIds(),
                $this->userService->getUserDetail()->Person,
            );
            $this->flashManualPairingOutcome($outcome);
        } catch (BankTransactionAmountMismatch|BankTransactionPairingNotAllowed|InvalidArgumentException $e) {
            $this->flashMessage($e->getMessage(), 'danger');
        }

        $this->redirect('detail', ['id' => $accountId, 'unitId' => $this->getUnitId(), 'transactionView' => $transactionView]);
    }

    public function actionPairTransactionToInvoice(int $accountId, string $transactionKey, int $invoiceId, ?string $transactionView = null): void
    {
        $this->assertCanViewBankAccount($accountId);
        $transactionView = $this->normalizeTransactionView($transactionView);

        if (! $this->canAccessInvoices()) {
            $this->flashMessage('Fakturace je zatím dostupná jen uživatelům v testovacím programu.', 'warning');
            $this->redirect('detail', ['id' => $accountId, 'unitId' => $this->getUnitId(), 'transactionView' => $transactionView]);
        }

        try {
            $outcome = $this->manualPairingService->pairTransactionToInvoice(
                $accountId,
                $transactionKey,
                $invoiceId,
                array_keys($this->unitService->getReadUnits($this->user)),
                $this->userService->getUserDetail()->Person,
            );
            $this->flashManualPairingOutcome($outcome);
        } catch (BankTransactionAmountMismatch|BankTransactionPairingNotAllowed|InvalidArgumentException $e) {
            $this->flashMessage($e->getMessage(), 'danger');
        }

        $this->redirect('detail', ['id' => $accountId, 'unitId' => $this->getUnitId(), 'transactionView' => $transactionView]);
    }

    public function actionNew(): void
    {
        if ($this->canEdit()) {
            return;
        }

        $this->denyAccess();
    }

    public function actionEdit(int $id): void
    {
        $this->assertCanEditBankAccount($id);
        $this->id = $id;
    }

    protected function beforeRender(): void
    {
        parent::beforeRender();

        $this->setSettingsTemplateParameters();
    }

    public function renderEdit(int $id): void
    {
        $canAccessInvoices = $this->canAccessInvoices();
        $groupsCount = $this->queryBus->handle(new CountGroupsWithBankAccountQuery(new BankAccountId($id)));
        $invoiceSequencesCount = $canAccessInvoices ? $this->accounts->countInvoiceSequencesUsingBankAccount($id) : 0;
        $subunitGroupsCount = $this->accounts->countGroupsDetachedByDisallowForSubunits($id);
        $subunitInvoiceSequencesCount = $canAccessInvoices
            ? $this->accounts->countInvoiceSequencesDetachedByDisallowForSubunits($id)
            : 0;

        $this->template->setParameters([
            'account' => $this->findBankAccount($id),
            'canAccessInvoices' => $canAccessInvoices,
            'groupsCount' => $groupsCount,
            'invoiceSequencesCount' => $invoiceSequencesCount,
            'subunitGroupsCount' => $subunitGroupsCount,
            'subunitInvoiceSequencesCount' => $subunitInvoiceSequencesCount,
            'disallowSubunitsConfirm' => $canAccessInvoices
                ? sprintf(
                    'Opravdu chceš odebrat přístup oddílům? Účet se odpojí z %d platebních skupin a %d fakturačních řad podřízených jednotek. Historie spárování zůstane zachována.',
                    $subunitGroupsCount,
                    $subunitInvoiceSequencesCount,
                )
                : sprintf(
                    'Opravdu chceš odebrat přístup oddílům? Účet se odpojí z %d platebních skupin podřízených jednotek. Historie spárování zůstane zachována.',
                    $subunitGroupsCount,
                ),
            'removeConfirm' => $canAccessInvoices
                ? sprintf(
                    'Opravdu chceš odstranit tento bankovní účet? Účet se odpojí z %d platebních skupin a %d fakturačních řad, jeho importy a transakce se smažou, ale historické informace u plateb, faktur a auditních záznamů párování zůstanou zachovány.',
                    $groupsCount,
                    $invoiceSequencesCount,
                )
                : sprintf(
                    'Opravdu chceš odstranit tento bankovní účet? Účet se odpojí z %d platebních skupin, jeho importy a transakce se smažou, ale historické informace u plateb a auditních záznamů párování zůstanou zachovány.',
                    $groupsCount,
                ),
        ]);
    }

    public function actionDefault(): void
    {
        $this->template->setParameters([
            'canEdit' => $this->canEdit(),
        ]);
    }

    public function actionDetail(int $id, ?int $paymentId = null, ?int $invoiceId = null, ?string $transactionView = null): void
    {
        $this->assertCanViewBankAccount($id);
        $this->transactionView = $this->normalizeTransactionView($transactionView);

        if ($invoiceId !== null && ! $this->canAccessInvoices()) {
            $this->flashMessage('Fakturace je zatím dostupná jen uživatelům v testovacím programu.', 'warning');
            $this->redirect('detail', ['id' => $id, 'unitId' => $this->getUnitId()]);
        }
    }

    public function renderDetail(int $id, ?int $paymentId = null, ?int $invoiceId = null, ?string $transactionView = null): void
    {
        $this->transactionView = $this->normalizeTransactionView($transactionView);
        $account = $this->accounts->find($id) ?? throw new RuntimeException('Bankovní účet nebyl nalezen.');
        $readableUnitIds = array_keys($this->unitService->getReadUnits($this->user));
        $groupNames = $this->resolveGroupNames($readableUnitIds);
        $canAccessInvoices = $this->canAccessInvoices();
        $this->detail = $this->detailViewFactory->create($id, $groupNames, $readableUnitIds, $paymentId, $invoiceId, $canAccessInvoices, $this->transactionView);

        $this->template->setParameters([
            'account' => $account,
            'canAccessInvoices' => $canAccessInvoices,
            'groupNames' => $groupNames,
            'transactionRows' => $this->detail->transactionRows,
            'importBatches' => $this->detail->importBatches,
            'focusTargetLabel' => $this->detail->focusTargetLabel,
            'warningMessage' => $this->detail->warningMessage,
            'errorMessage' => $this->detail->errorMessage,
            'canImportGpc' => $this->canImportGpcForAccount($account),
            'transactionView' => $this->transactionView,
            'transactionViewIncoming' => self::TRANSACTION_VIEW_INCOMING,
            'transactionViewAll' => self::TRANSACTION_VIEW_ALL,
            'paymentId' => $paymentId,
            'invoiceId' => $invoiceId,
        ]);
    }

    protected function createComponentForm(): BankAccountForm
    {
        // The form can be submitted through any action, so it checks the rights itself. Editing an account
        // is checked in actionEdit(), which is the only place that sets the edited id.
        if (! $this->canEdit()) {
            $this->denyAccess();
        }

        return $this->formFactory->create($this->id);
    }

    protected function createComponentGrid(): DataGrid
    {
        $grid = $this->gridFactory->createSimpleGrid();
        $grid->rememberListState();
        $accounts = $this->accounts->findByUnit($this->getCurrentUnitId());
        $gpcImportableAccountIds = $this->resolveGpcImportableAccountIds($accounts);

        $grid->addColumnLink('name', 'Název', 'detail', null, ['id' => 'id'])
            ->setSortable();

        $grid->addColumnText('number', 'Číslo účtu')
            ->setSortable();

        $grid->addColumnText('source', 'Zdroj transakcí')
            ->setRenderer(static function (array $account): Html|string {
                if ($account['source'] === '') {
                    return '';
                }

                $isFio = $account['sourceType'] === BankTransactionSource::FIO->value;
                $badge = Html::el('span')
                    ->setAttribute('class', $isFio ? 'badge text-bg-success' : 'badge text-bg-secondary');
                $badge->addHtml(
                    Html::el('i')->setAttribute(
                        'class',
                        $isFio ? 'fi fi-rr-check' : 'fi fi-rr-file-upload',
                    ),
                );
                $badge->addText(' '.$account['source']);

                return $badge;
            });

        $grid->addColumnDateTime('createdAt', 'Přidáno')
            ->setFormat('j.n. Y')
            ->setSortable();

        $grid->addFilterText('search', '', ['name', 'number'])
            ->setPlaceholder('Hledat účet...');

        $grid->addAction('detail', '', 'detail', ['id' => 'id'])
            ->setIcon('fi fi-rr-search')
            ->setTitle('Detail')
            ->setClass('btn btn-sm btn-light');

        $grid->addAction('gpcImport', '', 'gpcImportDialog:open!', ['bankAccountId' => 'id'])
            ->setIcon('fi fi-rr-file-import')
            ->setTitle('Importovat GPC soubor')
            ->setClass('btn btn-sm btn-light ajax')
            ->setRenderCondition(
                static fn (array $account): bool => isset($gpcImportableAccountIds[$account['id']]),
            );

        $grid->addAction('settings', '', 'edit', ['id' => 'id'])
            ->setIcon('fi fi-rr-settings')
            ->setTitle('Nastavení')
            ->setClass('btn btn-sm btn-light');

        $grid->setDefaultSort(['name' => DataGrid::SORT_ASC]);
        $grid->setDataSource(array_map(
            static fn (BankAccount $account): array => [
                'id' => $account->getId(),
                'name' => $account->getName(),
                'number' => (string) $account->getNumber(),
                'source' => (
                    $account->getTransactionSource() === BankTransactionSource::FIO
                    && $account->getToken() === null
                ) ? '' : $account->getTransactionSource()->label(),
                'sourceType' => $account->getTransactionSource()->value,
                'createdAt' => $account->getCreatedAt(),
            ],
            $accounts,
        ));

        return $grid;
    }

    protected function createComponentTransactionsGrid(): DataGrid
    {
        $detail = $this->detail ?? $this->resolveDetailForCurrentRequest();

        return $this->detailViewFactory->createTransactionsGrid(
            $detail->transactionRows ?? [],
            $this->transactionView === self::TRANSACTION_VIEW_INCOMING,
            false,
        );
    }

    protected function createComponentGpcImportDialog(): GpcImportDialog
    {
        $dialog = new GpcImportDialog(
            $this->accounts,
            $this->bankService,
            $this->userService,
            fn (int $bankAccountId): bool => $this->canImportGpcForAccountId($bankAccountId),
            fn (): array => $this->getEditableGroupIds(),
        );

        $dialog->onSuccess[] = function (int $bankAccountId): void {
            if (! $this->isAjax()) {
                $this->redirect('this');
            }

            if ($this->getAction() === 'detail' && (int) $this->getParameter('id') === $bankAccountId) {
                $this->redrawControl('transactions');
                $this->redrawControl('importBatches');
            }
        };

        return $dialog;
    }

    private function canEdit(?int $unitId = null): bool
    {
        $unitId ??= $this->getUnitId();

        if ($this->authorizator->isAllowed(UnitResource::EDIT, $unitId)) {
            return true;
        }

        // Bank accounts of non-OUs (e.g. troops) belong to the parent OU
        return $this->queryBus->handle(new ActiveSkautisRoleQuery())->isAccountantOf($unitId)
            && $this->unitService->getOfficialUnitId($unitId) === $unitId;
    }

    /**
     * @param  int[]              $readableUnitIds
     * @return array<int, string>
     */
    private function resolveGroupNames(array $readableUnitIds): array
    {
        $groupNames = [];

        foreach ($this->queryBus->handle(new GetGroupList($readableUnitIds, false)) as $group) {
            $groupNames[$group->getId()] = $group->getName();
        }

        return $groupNames;
    }

    private function resolveDetailForCurrentRequest(): BankAccountDetail
    {
        $id = (int) $this->getParameter('id');
        $paymentId = $this->getParameter('paymentId');
        $invoiceId = $this->getParameter('invoiceId');
        $readableUnitIds = array_keys($this->unitService->getReadUnits($this->user));

        return $this->detailViewFactory->create(
            $id,
            $this->resolveGroupNames($readableUnitIds),
            $readableUnitIds,
            $paymentId !== null ? (int) $paymentId : null,
            $invoiceId !== null ? (int) $invoiceId : null,
            $this->canAccessInvoices(),
            $this->transactionView,
        );
    }

    private function normalizeTransactionView(?string $transactionView): string
    {
        return $transactionView === self::TRANSACTION_VIEW_ALL
            ? self::TRANSACTION_VIEW_ALL
            : self::TRANSACTION_VIEW_INCOMING;
    }

    private function canAccessInvoices(): bool
    {
        return $this->authorizator->isAllowed(InvoiceAccess::ACCESS, null);
    }

    private function assertCanViewBankAccount(int $id): void
    {
        $account = $this->accounts->find($id);

        if ($account === null) {
            throw new BadRequestException('Bankovní účet neexistuje');
        }

        if ($this->canEdit($account->getUnitId())) {
            return;
        }

        if ($account->isAllowedForSubunits() && $this->isSubunitOf($account->getUnitId())) {
            return;
        }

        $role = $this->queryBus->handle(new ActiveSkautisRoleQuery());
        if (! $role instanceof SkautisRole) {
            throw new BadRequestException('Nepodařilo se ověřit roli uživatele');
        }

        if (
            $role->getUnitId() === $account->getUnitId()
            && $role->isBasicUnit()
            && ($role->isAccountant() || $role->isOfficer() || $role->isEventManager())
        ) {
            return;
        }

        $this->denyAccess();
    }

    private function assertCanEditBankAccount(int $id): void
    {
        if (! $this->canEdit()) {
            $this->denyAccess();
        }

        $account = $this->findBankAccount($id);
        if ($account === null) {
            throw new BadRequestException('Bankovní účet neexistuje');
        }

        if ($this->canEdit($account->getUnitId())) {
            return;
        }

        $this->denyAccess();
    }

    private function isSubunitOf(int $unitId): bool
    {
        $currentUnitId = $this->getCurrentUnitId()->toInt();

        foreach ($this->queryBus->handle(new SubunitListQuery(UnitId::fromInt($unitId))) as $subunit) {
            if (! $subunit instanceof Unit) {
                continue;
            }

            if ($subunit->getId() === $currentUnitId) {
                return true;
            }
        }

        return false;
    }

    private function findBankAccount(int $id): ?BankAccount
    {
        return $this->accounts->find($id);
    }

    /**
     * @param  BankAccount[]    $accounts
     * @return array<int, true>
     */
    private function resolveGpcImportableAccountIds(array $accounts): array
    {
        return array_reduce(
            $accounts,
            function (array $importableAccountIds, BankAccount $account): array {
                if ($this->canImportGpcForAccount($account)) {
                    $importableAccountIds[$account->getId()] = true;
                }

                return $importableAccountIds;
            },
            [],
        );
    }

    /**
     * Pairing completes the payment, so it is allowed only in groups the user may edit.
     *
     * @return int[]
     */
    private function getEditableGroupIds(): array
    {
        $groups = $this->queryBus->handle(new GetGroupList($this->getEditableUnits(), false));

        return array_map(static fn ($group): int => $group->getId(), $groups);
    }

    private function flashManualPairingOutcome(BankAccountManualPairingOutcome $outcome): void
    {
        $this->flashMessage($outcome->successMessage, 'success');

        foreach ($outcome->warnings as $warning) {
            $this->flashMessage($warning, 'warning');
        }
    }

    private function canImportGpcForAccountId(int $id): bool
    {
        $account = $this->findBankAccount($id);

        return $account !== null && $this->canImportGpcForAccount($account);
    }

    private function canImportGpcForAccount(BankAccount $account): bool
    {
        return $this->canEdit($account->getUnitId())
            && $account->getTransactionSource()->value === BankTransactionSource::GPC->value;
    }
}
