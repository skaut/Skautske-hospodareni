<?php

declare(strict_types=1);

namespace App\Presentation\Travel\Accessory\Components;

use App\Components\Grids\BaseGridControl;
use App\Components\Grids\GridFactory;
use App\Model\Travel\TravelService;
use App\Model\Travel\VehicleLinkedRecord;
use App\Model\Travel\VehicleNotFound;
use App\Model\Unit\UnitService;
use Contributte\Datagrid\Column\Action\Confirmation\StringConfirmation;
use Contributte\Datagrid\Datagrid;

class VehicleGrid extends BaseGridControl
{
    public function __construct(
        private int $unitId,
        private bool $archived,
        private TravelService $travel,
        private UnitService $units,
        private GridFactory $gridFactory,
    ) {
    }

    protected function createComponentGrid(): Datagrid
    {
        $units = $this->units->getSubunitPairs($this->unitId);

        $grid = $this->gridFactory->createSimpleGrid(
            __DIR__.'/templates/VehicleGrid.latte',
            ['units' => $units, 'archived' => $this->archived],
        );
        $grid->rememberListState();

        $grid->addColumnText('type', 'Typ')
            ->setSortable();

        $grid->addColumnLink('registration', 'SPZ', ':Travel:Vehicle:detail')
            ->setFilterText();
        $grid->addColumnText('consumption', 'Ø spotřeba (l/100 km)');

        $grid->addColumnText('subunit', 'Oddíl')
            ->setFilterSelect($units, 'subunitId')->setPrompt('Všechny');

        $grid->addColumnDateTime('metadata.createdAt', 'Vytvořeno')
            ->setSortable('v.metadata.createdAt');

        $grid->addColumnDateTime('metadata.authorName', 'Vytvořil')
            ->setSortable('v.metadata.authorName');

        $grid->addFilterText('search', '', ['type', 'v.metadata.authorName', 'registration'])
            ->setPlaceholder('Typ vozdila, uživatel...');

        $grid->setDataSource($this->travel->getVehiclesByFilter($this->unitId, $this->archived));

        $grid->addAction('edit', '', ':Travel:Vehicle:detail', ['id' => 'id'])
            ->setIcon('fi fi-rr-edit')
            ->setTitle('Detail vozidla')
            ->setClass('btn btn-sm btn-light');

        if ($this->archived) {
            $grid->addAction('restore', '', 'restore!', ['id' => 'id'])
                ->setIcon('fi fi-rr-rotate-left')
                ->setTitle('Obnovit vozidlo')
                ->setClass('btn btn-sm btn-outline-secondary');

            return $grid;
        }

        $grid->addAction('delete', '', 'remove!', ['id' => 'id'])
            ->setIcon('fi fi-rr-trash')
            ->setTitle('Smazat vozidlo')
            ->setClass('btn btn-sm btn-outline-danger')
            ->setConfirmation(
                new StringConfirmation('Opravdu chceš smazat řádek %s?', 'registration'),
            );

        return $grid;
    }

    public function handleRemove(int $id): void
    {
        $vehicle = $this->travel->getVehicleDTO($id);
        if ($vehicle === null) {
            $this->flashMessage('Vozidlo nebylo nalezeno', 'warning');
            $this->redirectToList();

            return;
        }

        if ($vehicle->getUnitId() !== $this->unitId) {
            $this->flashMessage('Nemáte oprávnění k vozidlu', 'danger');
            $this->redirectToList();

            return;
        }

        try {
            $this->travel->removeVehicle($id);
            $this->flashMessage('Vozidlo bylo odebráno.');
        } catch (VehicleLinkedRecord) {
            $this->flashMessage('Nelze smazat vozidlo s cestovními příkazy.', 'warning');
        } catch (VehicleNotFound) {
            $this->flashMessage('Vozidlo nebylo nalezeno', 'warning');
        }

        $this->redirectToList();
    }

    public function handleRestore(int $id): void
    {
        $vehicle = $this->travel->getVehicleDTO($id);
        if ($vehicle === null) {
            $this->flashMessage('Vozidlo nebylo nalezeno', 'warning');
            $this->redirectToList();

            return;
        }

        if ($vehicle->getUnitId() !== $this->unitId) {
            $this->flashMessage('Nemáte oprávnění k vozidlu', 'danger');
            $this->redirectToList();

            return;
        }

        try {
            $this->travel->restoreVehicle($id);
            $this->flashMessage('Vozidlo bylo vráceno mezi aktivní.', 'success');
        } catch (VehicleNotFound) {
            $this->flashMessage('Vozidlo nebylo nalezeno', 'warning');
        }

        $this->redirectToList();
    }

    private function redirectToList(): void
    {
        $this->getPresenter()->redirect(
            $this->archived ? ':Travel:VehicleList:archived' : ':Travel:VehicleList:default',
        );
    }
}
