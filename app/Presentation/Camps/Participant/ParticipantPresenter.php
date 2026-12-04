<?php

declare(strict_types=1);

namespace App\Presentation\Camps\Participant;

use App\Components\Factories\Participants\IParticipantListFactory;
use App\Components\Factories\Participants\IPersonPickerFactory;
use App\Components\Participants\ParticipantList;
use App\Components\Participants\PersonPicker;
use App\Http\ExcelResponse;
use App\Model\Auth\Resources\Camp;
use App\Model\Cashbook\Commands\Cashbook\AddCampParticipant;
use App\Model\Cashbook\Commands\Cashbook\CreateCampParticipant;
use App\Model\Cashbook\Commands\Cashbook\RemoveCampParticipant;
use App\Model\Cashbook\ReadModel\Queries\CampParticipantListQuery;
use App\Model\DTO\Participant\NonMemberParticipant;
use App\Model\DTO\Participant\Participant;
use App\Model\DTO\Participant\UpdateParticipant;
use App\Model\Event\Commands\Camp\ActivateAutocomputedParticipants;
use App\Model\Event\SkautisCampId;
use App\Model\Excel\ExcelService;
use App\Model\Export\ExportService;
use App\Model\Participant\ParticipantService;
use App\Model\Participant\Payment\EventType;
use App\Model\Services\PdfRenderer;
use App\Presentation\Camps\BasePresenter;
use Assert\Assertion;
use LogicException;
use Nette\Utils\Strings;
use Skautis\Wsdl\PermissionException;

use function date;
use function in_array;
use function sprintf;

final class ParticipantPresenter extends BasePresenter
{
    private bool $canAddParticipants;

    private ExportService $exportService;

    private ExcelService $excelService;

    private bool $isAllowParticipantUpdate;

    private bool $isAllowParticipantDelete;

    public function __construct(
        ExportService $export,
        ExcelService $excel,
        private PdfRenderer $pdf,
        private IPersonPickerFactory $personPickerFactory,
        private IParticipantListFactory $participantListFactory,
        private ParticipantService $participants,
    ) {
        parent::__construct();

        $this->exportService = $export;
        $this->excelService = $excel;
    }

    protected function startup(): void
    {
        parent::startup();

        $this->canAddParticipants = $this->authorizator->isAllowed(Camp::ADD_PARTICIPANT, $this->aid);
        $this->isAllowParticipantDelete = $this->authorizator->isAllowed(Camp::REMOVE_PARTICIPANT, $this->aid);
        $this->isAllowParticipantUpdate = $this->authorizator->isAllowed(Camp::UPDATE_PARTICIPANT, $this->aid);

        $this->template->setParameters([
            'canAddParticipants' => $this->canAddParticipants,
        ]);
    }

    public function renderDefault(int $aid, ?int $uid = null, bool $dp = false, ?string $sort = null, bool $regNums = false): void
    {
        $authorizator = $this->authorizator;

        if (! $authorizator->isAllowed(Camp::ACCESS_PARTICIPANTS, $aid)) {
            $this->flashMessage('Nemáte právo prohlížet účastníky', 'danger');
            $this->redirect('Default:');
        }

        // Osobní údaje nečlenů se načítají ze skautISu ještě před výstupem, aby chyba neusekla stránku.
        $this['participantList']->loadPersonalDataWarnings();

        $this->template->setParameters([
            'isAllowParticipantUpdateLocal' => $this->isAllowParticipantDelete,
            'missingAvailableAutoComputed' => ! $this->event->isRealAutoComputed() && $authorizator->isAllowed(Camp::SET_AUTOMATIC_PARTICIPANTS_CALCULATION, $aid),
        ]);

        if (! $this->isAjax()) {
            return;
        }

        $this->redrawControl('contentSnip');
    }

    public function handleActivateAutocomputedParticipants(int $aid): void
    {
        $this->commandBus->handle(new ActivateAutocomputedParticipants(new SkautisCampId($aid)));
        $this->flashMessage('Byl aktivován automatický výpočet seznamu osobodnů.');
        $this->redirect('this');
    }

    public function actionExportExcel(int $aid): void
    {
        try {
            $participantsDTO = $this->campParticipants();
            $spreadsheet = $this->excelService->getCampParticipants($participantsDTO);
            $this->sendResponse(new ExcelResponse(Strings::webalize($this->event->getDisplayName()).'-'.date('Y_n_j'), $spreadsheet));
        } catch (PermissionException $ex) {
            $this->flashMessage('Nemáte oprávnění k záznamu osoby! ('.$ex->getMessage().')', 'danger');
            $this->redirect('default', ['aid' => $aid]);
        }
    }

    protected function createComponentPersonPicker(): PersonPicker
    {
        Assertion::true($this->canAddParticipants);

        $picker = $this->personPickerFactory->create($this->getCurrentUnitId(), $this->campParticipants());

        $picker->onSelect[] = function (array $personIds): void {
            foreach ($personIds as $personId) {
                $this->commandBus->handle(new AddCampParticipant($this->event->getId(), $personId));
            }
        };

        $picker->onRemove[] = function (array $participantIds): void {
            if (! $this->isAllowParticipantDelete) {
                $this->denyAccess('Nemáte právo mazat účastníky.');
            }

            $this->removeParticipants($participantIds);
        };

        $picker->onNonMemberAdd[] = function (NonMemberParticipant $participant): void {
            $this->commandBus->handle(new CreateCampParticipant($this->event->getId(), $participant));
        };

        return $picker;
    }

    protected function createComponentParticipantList(): ParticipantList
    {
        $control = $this->participantListFactory->create(
            (int) $this->aid,
            $this->campParticipants(),
            true,
            true,
            true,
            $this->isAllowParticipantUpdate,
            $this->isAllowParticipantDelete,
            $this->event->isOnlineLogin(),
            true,
        );

        $control->onUpdate[] = function (array $updates): void {
            foreach ($updates as $u) {
                if (! $u instanceof UpdateParticipant) {
                    throw new LogicException('Assertion failed.');
                }
                if (! in_array($u->getField(), UpdateParticipant::getCampFields())) {
                    $this->flashMessage(sprintf('Nelze upravit pole: %s', $u->getField()), 'warning');
                    $this->redirect('this');
                }

                $this->participants->update(EventType::CAMP(), $u);
            }
        };

        $control->onRemove[] = $this->removeParticipants(...);

        return $control;
    }

    public function actionExport(int $aid, bool $download = false): void
    {
        try {
            $template = $this->exportService->getParticipants($aid, EventType::CAMP);
            $this->sendResponse($this->pdf->createResponse($template, 'seznam-ucastniku.pdf', true, $download));
        } catch (PermissionException $ex) {
            $this->flashMessage('Nemáte oprávnění k záznamu osoby! ('.$ex->getMessage().')', 'danger');
            $this->redirect('default', ['aid' => $this->aid]);
        }
    }

    /** @param int[] $participantIds */
    private function removeParticipants(array $participantIds): void
    {
        foreach ($participantIds as $participantId) {
            $this->commandBus->handle(new RemoveCampParticipant($participantId));
        }
    }

    /** @return Participant[] */
    private function campParticipants(): array
    {
        return $this->queryBus->handle(new CampParticipantListQuery($this->event->getId()));
    }
}
