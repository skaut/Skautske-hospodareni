<?php

declare(strict_types=1);

namespace App\Components\Participants;

use App\Components\BaseControl;
use App\Model\Common\Services\QueryBus;
use App\Model\Common\UnitId;
use App\Model\DTO\Participant\NonMemberParticipant;
use App\Model\DTO\Participant\Participant;
use App\Model\Participant\ReadModel\Queries\PotentialParticipantListQuery;
use App\Model\Unit\ReadModel\Queries\SubunitListQuery;
use App\Model\Unit\ReadModel\Queries\UnitQuery;
use App\Model\Unit\Unit;
use Cake\Chronos\ChronosDate;
use Component\Forms\BaseForm;
use LogicException;
use Nette\Application\Attributes\Persistent;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_unique;
use function array_values;
use function preg_split;

use const PREG_SPLIT_NO_EMPTY;

/**
 * @method void onSelect(int[] $personIds)
 * @method void onRemove(int[] $participantIds)
 * @method void onNonMemberAdd(NonMemberParticipant $participant)
 */
final class PersonPicker extends BaseControl
{
    #[Persistent]
    public ?string $unitId = null;

    #[Persistent]
    public bool $directMemberOnly = false;

    /** @var callable[] */
    public array $onSelect = [];

    /** @var callable[] */
    public array $onRemove = [];

    /** @var callable[] */
    public array $onNonMemberAdd = [];

    /** @param Participant[] $currentParticipants */
    public function __construct(
        private UnitId $userUnitId,
        private array $currentParticipants,
        private QueryBus $queryBus,
    ) {
    }

    /** Shows people of another unit; in ajax only the picker is redrawn, so unsaved moves stay in the browser. */
    public function handleShowUnit(): void
    {
        if (! $this->getPresenter()->isAjax()) {
            $this->redirect('this');
        }

        $this->redrawControl('persons');
    }

    public function render(): void
    {
        $this->redrawControl(); // Always redraw

        $unitId = $this->selectedUnitId();
        $unit = $this->queryBus->handle(new UnitQuery($unitId));
        if (! $unit instanceof Unit) {
            throw new LogicException('Assertion failed.');
        }
        $this->template->setFile(__DIR__.'/templates/PersonPicker.latte');
        $this->template->setParameters([
            'directMemberOnly' => $this->directMemberOnly,
            'members' => $this->unitMembers(),
            'unit' => $unit,
            'subunits' => $this->queryBus->handle(new SubunitListQuery(UnitId::fromInt($unitId))),
            'parentUnit' => $unit->getParentId() !== null
                ? $this->queryBus->handle(new UnitQuery($unit->getParentId()))
                : null,
        ]);
        $this->template->render();
    }

    private function selectedUnitId(): int
    {
        if ($this->unitId !== null) {
            return (int) $this->unitId;
        }

        return $this->userUnitId->toInt();
    }

    /**
     * Uloží najednou všechny přesuny osob, které uživatel provedl v prohlížeči: přidání osob z jednotek
     * a odebrání účastníků. Přidají se jen osoby, které ještě nejsou účastníky, a odeberou jen účastníci
     * této akce, takže opakované odeslání téhož požadavku nic nezdvojí.
     */
    protected function createComponentSaveForm(): BaseForm
    {
        $form = new BaseForm();
        $form->addHidden('add');
        $form->addHidden('remove');
        $form->addSubmit('send', 'Uložit');

        $form->onSuccess[] = function (BaseForm $form): void {
            /** @var array{add: string, remove: string} $values */
            $values = $form->getValues('array');

            // People may come from several units the user switched between, so the IDs are not limited to the shown unit.
            $currentPersonIds = array_map(fn (Participant $participant): int => $participant->getPersonId(), $this->currentParticipants);
            $personIds = array_values(array_diff(array_unique(self::parseIds($values['add'])), $currentPersonIds));
            $currentIds = array_map(fn (Participant $participant): int => $participant->getId(), $this->currentParticipants);
            $participantIds = array_values(array_intersect(self::parseIds($values['remove']), $currentIds));

            if ($participantIds !== []) {
                $this->onRemove($participantIds);
            }

            if ($personIds !== []) {
                $this->onSelect($personIds);
            }

            $this->flashMessage('Změny v seznamu účastníků byly uloženy.', 'success');
            $this->redirect('this');
        };

        return $form;
    }

    /** @return int[] */
    private static function parseIds(string $ids): array
    {
        return array_filter(array_map(intval(...), preg_split('/,/', $ids, -1, PREG_SPLIT_NO_EMPTY) ?: []), fn (int $id): bool => $id > 0);
    }

    protected function createComponentNonMemberParticipantForm(): BaseForm
    {
        $form = new BaseForm();

        $form->addText('firstName', 'Jméno')
            ->setRequired('Musíte vyplnit křestní jméno.');

        $form->addText('lastName', 'Příjmení')
            ->setRequired('Musíte vyplnit příjmení.');

        $form->addText('street', 'Ulice')
            ->setRequired('Musíte vyplnit ulici.');

        $form->addText('city', 'Město')
            ->setRequired('Musíte vyplnit město.');

        $form->addText('postcode', 'PSČ')
            ->setRequired('Musíte vyplnit PSČ.');

        $form->addText('nick', 'Přezdívka');

        $form->addRadioList('sex', 'Pohlaví', [
            'male' => 'Muž',
            'female' => 'Žena',
        ])
            ->setRequired('Musíte vybrat pohlaví.');

        $form->addDate('birthday', 'Dat. nar.');

        $form->addSubmit('send', 'Založit účastníka')
            ->setHtmlAttribute('class', 'btn btn-primary');

        $form->onSuccess[] = function (BaseForm $form): void {
            /** @var array<string, mixed> $values */
            $values = $form->getValues('array');

            $this->onNonMemberAdd(
                new NonMemberParticipant(
                    $values['firstName'],
                    $values['lastName'],
                    $values['nick'],
                    $values['sex'],
                    $values['birthday'] === null ? null : new ChronosDate($values['birthday']),
                    $values['street'],
                    $values['city'],
                    (string) $values['postcode'],
                ),
            );

            $this->flashMessage('Účastník byl přidán', 'success');
            $this->redirect('this');
        };

        return $form;
    }

    /**
     * Members of the shown unit in the order of the list; a member who is already a participant carries the
     * participant ID, so the browser can show them only while their removal is not saved.
     *
     * @return list<array{personId: int, name: string, participantId: int|null}>
     */
    private function unitMembers(): array
    {
        $participantIds = [];
        foreach ($this->currentParticipants as $participant) {
            $participantIds[$participant->getPersonId()] = $participant->getId();
        }

        $members = $this->queryBus->handle(
            new PotentialParticipantListQuery(UnitId::fromInt($this->selectedUnitId()), $this->directMemberOnly, []),
        );

        $rows = [];
        foreach ($members as $personId => $name) {
            $rows[] = ['personId' => $personId, 'name' => $name, 'participantId' => $participantIds[$personId] ?? null];
        }

        return $rows;
    }
}
