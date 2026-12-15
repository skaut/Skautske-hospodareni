<?php

declare(strict_types=1);

namespace App\Presentation\Travel\Default;

use App\Components\DataGrid;
use App\Components\Grids\GridFactory;
use App\Components\Travel\CommandListDataSource;
use App\Model\DTO\Travel\Command;
use App\Model\Travel\TravelService;
use App\Presentation\Travel\TravelBasePresenter;

use function array_column;
use function array_filter;
use function array_unique;

final class DefaultPresenter extends TravelBasePresenter
{
    public function __construct(
        private readonly TravelService $travelService,
        private readonly GridFactory $gridFactory,
    ) {
        parent::__construct();
    }

    protected function startup(): void
    {
        parent::startup();

        $this->template->setParameters([
            'unit' => $this->unitService->getOfficialUnit(),
        ]);
    }

    protected function createComponentGrid(): DataGrid
    {
        $commands = $this->travelService->getVisibleUserCommands($this->getReadableUnitIds(), $this->getLoggedInUserId());
        $vehicleIds = array_unique(array_filter(array_column($commands, 'vehicleId')));

        $grid = $this->gridFactory->createSimpleGrid(
            __DIR__.'/CommandGrid.latte',
            ['vehicles' => $this->travelService->findVehiclesByIds($vehicleIds)],
        );

        $grid->setPrimaryKey('id');

        $grid->addColumnLink('purpose', 'Účel cesty', ':Travel:Command:detail')
            ->setSortable()
            ->setFilterText();

        $grid->addColumnText('unit', 'Jednotka')->setSortable();
        $grid->addColumnText('passenger', 'Cestující')->setSortable();
        $grid->addColumnText('vehicle', 'Vozidlo');
        $grid->addColumnDateTime('firstTravelDate', 'První jízda')->setSortable();
        $grid->addColumnNumber('total', 'Cena')->setSortable();
        $grid->addColumnText('note', 'Poznámka');
        $grid->addColumnText('state', 'Stav')
            ->setSortable()
            ->setFilterSelect([
                Command::STATE_IN_PROGRESS => 'Rozpracovaný',
                Command::STATE_CLOSED => 'Uzavřený',
            ])->setPrompt('Všechny');

        $grid->addYearFilter('year', 'Rok')
            // The select hands a year over as int (Nette casts numeric option keys), the URL as string.
            ->setCondition(function (CommandListDataSource $dataSource, int|string $year): void {
                $dataSource->filterByYear($year === DataGrid::OPTION_ALL ? null : (int) $year);
            });

        $grid->addFilterText('search', '', ['purpose', 'passenger'])
            ->setPlaceholder('Účel cesty, cestující...');

        $grid->setDefaultFilter(['state' => Command::STATE_IN_PROGRESS], false);
        $grid->setDataSource(new CommandListDataSource($commands));
        $grid->setDefaultSort(['firstTravelDate' => DataGrid::SORT_DESC]);

        $grid->addAction('detail', '', ':Travel:Command:detail')
            ->setIcon('fi fi-rr-search')
            ->setTitle('Detail')
            ->setClass('btn btn-sm btn-primary');

        return $grid;
    }
}
