<?php

declare(strict_types=1);

namespace App\Presentation;

use App\BasePresenter;
use App\BaseSectionPresenter;
use App\Components\DataGrid;
use App\Components\Factories\Camps\IExportDialogFactory as ICampsExportDialogFactory;
use App\Components\Factories\Event\IExportDialogFactory as IEventsExportDialogFactory;
use App\Components\Factories\Payment\ICreateButtonFactory;
use App\Components\Factories\Payment\IPairButtonFactory;
use App\Components\Grids\GridFactory;
use App\Model\Auth\IAuthorizator;
use App\Model\Common\Services\QueryBus;
use App\Model\Common\UnitId;
use App\Model\Invoice\Entity\Invoice;
use App\Model\Invoice\Repository\InvoiceRepository;
use App\Model\Invoice\Repository\InvoiceSequenceRepository;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\PaymentService;
use App\Model\Travel\TravelService;
use App\Model\Unit\UnitService;
use App\Presentation\Admin\BugReports\BugReportsPresenter;
use App\Presentation\Camps\Default\DefaultPresenter as CampsDefaultPresenter;
use App\Presentation\Education\Default\DefaultPresenter as EducationDefaultPresenter;
use App\Presentation\Events\Default\DefaultPresenter as EventsDefaultPresenter;
use App\Presentation\Payments\GroupList\GroupListPresenter;
use App\Presentation\Payments\InvoiceList\InvoiceListPresenter;
use App\Presentation\Payments\InvoiceSequenceList\InvoiceSequenceListPresenter;
use App\Presentation\Settings\BankAccounts\BankAccountsPresenter;
use App\Presentation\Travel\Accessory\Components\VehicleGrid;
use App\Presentation\Travel\Default\DefaultPresenter as TravelDefaultPresenter;
use Codeception\Test\Unit;
use Contributte\Datagrid\Datagrid as BaseDatagrid;
use Contributte\Datagrid\DataSource\IDataSource;
use Contributte\Datagrid\Storage\IStateStorage;
use Contributte\Datagrid\Utils\Sorting;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use LogicException;
use Mockery;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Nette\Security\UserStorage;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

/** List pages remember their filters, sort and page in the session (#2459); grids inside detail pages do not. */
final class ListGridStateTest extends Unit
{
    protected function _after(): void
    {
        Mockery::close();
    }

    /** @return array<string, array{callable(self): BaseDatagrid}> */
    public static function listGrids(): array
    {
        return [
            'akce' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(
                new EventsDefaultPresenter(Mockery::mock(IEventsExportDialogFactory::class), new GridFactory()),
            )],
            'tábory' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(
                new CampsDefaultPresenter(new GridFactory(), Mockery::mock(ICampsExportDialogFactory::class)),
            )],
            'vzdělávačky' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(new EducationDefaultPresenter(new GridFactory()))],
            'cesťáky' => [static function (self $test): BaseDatagrid {
                $travel = Mockery::mock(TravelService::class);
                $travel->shouldReceive('getVisibleUserCommands', 'findVehiclesByIds')->andReturn([]);

                return $test->presenterGrid(new TravelDefaultPresenter($travel, new GridFactory()));
            }],
            'vozidla' => [static function (self $test): BaseDatagrid {
                $units = Mockery::mock(UnitService::class);
                $units->shouldReceive('getSubunitPairs')->andReturn([]);
                $travel = Mockery::mock(TravelService::class);
                $travel->shouldReceive('getVehiclesByFilter')->andReturn($test->queryBuilder());
                $control = new VehicleGrid(1, false, $travel, $units, new GridFactory());

                return (new ReflectionMethod($control, 'createComponentGrid'))->invoke($control);
            }],
            'platební skupiny' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(new GroupListPresenter(
                new GridFactory(),
                Mockery::mock(IPairButtonFactory::class),
                Mockery::mock(ICreateButtonFactory::class),
                Mockery::mock(PaymentService::class),
                Mockery::mock(BankAccountService::class),
            ))],
            'faktury' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(
                $test->withoutConstructor(InvoiceListPresenter::class),
                ['gridFactory' => new GridFactory(), 'invoiceRepository' => $test->repository(InvoiceRepository::class)],
            )],
            'řady faktur' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(
                $test->withoutConstructor(InvoiceSequenceListPresenter::class),
                ['gridFactory' => new GridFactory(), 'invoiceSequenceRepository' => $test->repository(InvoiceSequenceRepository::class)],
            )],
            'bankovní účty' => [static function (self $test): BaseDatagrid {
                $accounts = Mockery::mock(BankAccountService::class);
                $accounts->shouldReceive('findByUnit')->andReturn([]);
                $presenter = $test->withoutConstructor(BankAccountsPresenter::class);
                (new ReflectionProperty(BaseSectionPresenter::class, 'unitId'))->setValue($presenter, new UnitId(1));

                return $test->presenterGrid($presenter, ['gridFactory' => new GridFactory(), 'accounts' => $accounts]);
            }],
            'oznámení' => [static fn (self $test): BaseDatagrid => $test->presenterGrid(
                $test->withoutConstructor(\App\AnnouncementsPresenter::class),
                ['gridFactory' => new GridFactory(), 'visibleAnnouncements' => []],
            )],
            'nahlášené chyby' => [static function (self $test): BaseDatagrid {
                $repository = Mockery::mock(\App\Model\BugReport\Repository\TechnicalErrorReportRepository::class);
                $repository->shouldReceive('createGridQueryBuilder')->andReturn($test->queryBuilder());

                return $test->presenterGrid(
                    $test->withoutConstructor(BugReportsPresenter::class),
                    ['gridFactory' => new GridFactory(), 'repository' => $repository],
                );
            }],
        ];
    }

    /**
     * @param callable(self): BaseDatagrid $createGrid
     *
     * @dataProvider listGrids
     */
    public function testListGridRemembersStateAndSkipsStaleFilter(callable $createGrid): void
    {
        $grid = $createGrid($this);

        self::assertTrue((new ReflectionProperty(BaseDatagrid::class, 'rememberState'))->getValue($grid));
        $grid->setStateStorage($this->storage(['_grid_filters' => ['removedFilter' => '2025']]));

        $grid->findStorageValues();

        self::assertSame([], $grid->filter);
    }

    /** After a unit switch a remembered option (a subunit, a year) may be gone; the list must not stay empty for no visible reason. */
    public function testRememberedSelectValueThatIsNoLongerOfferedIsDropped(): void
    {
        $grid = $this->listGrid();
        $grid->setStateStorage($this->storage(['_grid_filters' => ['subunit' => 99, 'state' => 'closed', 'search' => 'Anna']]));

        $grid->findStorageValues();

        self::assertSame(['state' => 'closed', 'search' => 'Anna'], $grid->filter);
    }

    public function testDefaultFilterAppliesOnFirstVisitOnly(): void
    {
        $grid = $this->listGrid();
        $grid->setStateStorage($this->storage([]));
        $grid->findStorageValues();
        $grid->findDefaultFilter();
        self::assertSame(['state' => 'open'], $grid->filter);

        $grid = $this->listGrid();
        $grid->setStateStorage($this->storage(['_grid_filters' => ['state' => 'closed'], '_grid_has_filtered' => 1]));
        $grid->findStorageValues();
        $grid->findDefaultFilter();
        self::assertSame(['state' => 'closed'], $grid->filter);
    }

    /** A remembered sort is applied on every visit, so a column the invoice list cannot sort by would break the page for good. */
    public function testInvoiceListSortsThroughGetters(): void
    {
        $invoices = [];
        foreach (['Alfa', 'Beta'] as $id => $name) {
            $invoice = Mockery::mock(Invoice::class);
            $invoice->shouldReceive('getId')->andReturn($id);
            $invoice->shouldReceive('getCustomerDisplayName')->andReturn($name);
            $invoices[] = $invoice;
        }

        $repository = Mockery::mock(InvoiceRepository::class);
        $repository->shouldReceive('getGridByUnits')->andReturn($invoices);
        $dataSource = $this->presenterGrid(
            $this->withoutConstructor(InvoiceListPresenter::class),
            ['gridFactory' => new GridFactory(), 'invoiceRepository' => $repository],
        )->getDataSource();

        self::assertInstanceOf(IDataSource::class, $dataSource);
        $dataSource->sort(new Sorting(['customerDisplayName' => 'DESC']));
        self::assertSame([$invoices[1], $invoices[0]], [...$dataSource->getData()]);
    }

    /** A grid not opted in, e.g. one inside a detail page, keeps the global default of not remembering. */
    public function testGridsOutsideListPagesDoNotRemember(): void
    {
        $grid = (new GridFactory())->createSimpleGrid();

        self::assertFalse((new ReflectionProperty(BaseDatagrid::class, 'rememberState'))->getValue($grid));
    }

    /** @param array<string, mixed> $properties */
    public function presenterGrid(BasePresenter $presenter, array $properties = []): BaseDatagrid
    {
        $authorizator = Mockery::mock(IAuthorizator::class);
        $authorizator->shouldReceive('isAllowed')->andReturn(false);
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturn([]);
        $unitService = Mockery::mock(UnitService::class);
        $unitService->shouldReceive('getReadUnits')->andReturn([]);
        $properties += ['authorizator' => $authorizator, 'queryBus' => $queryBus, 'unitService' => $unitService];

        foreach ($properties as $name => $value) {
            $class = new ReflectionClass($presenter);
            while (! $class->hasProperty($name) || $class->getProperty($name)->getDeclaringClass()->getName() !== $class->getName()) {
                $class = $class->getParentClass() ?: throw new LogicException($name);
            }

            $class->getProperty($name)->setValue($presenter, $value);
        }

        $storage = Mockery::mock(UserStorage::class);
        $storage->shouldReceive('getState')->andReturn([true, new SimpleIdentity(1, [], ['access' => []]), null]);
        $presenter->injectPrimary(Mockery::mock(IRequest::class), Mockery::mock(IResponse::class), user: new User($storage));

        return (new ReflectionMethod($presenter, 'createComponentGrid'))->invoke($presenter);
    }

    /**
     * @param class-string<T> $class
     *
     * @return T
     *
     * @template T of object
     */
    public function withoutConstructor(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    /** @param class-string $class */
    public function repository(string $class): object
    {
        $repository = Mockery::mock($class);
        $repository->shouldReceive('getGridByUnits')->andReturn([]);

        return $repository;
    }

    public function queryBuilder(): QueryBuilder
    {
        return (new QueryBuilder(Mockery::mock(EntityManagerInterface::class)))->select('e')->from(stdClass::class, 'e');
    }

    private function listGrid(): DataGrid
    {
        $grid = (new GridFactory())->createSimpleGrid();
        $grid->rememberListState();
        $grid->addFilterSelect('subunit', 'Oddíl', [1 => 'První oddíl']);
        $grid->addFilterSelect('state', 'Stav', ['open' => 'Otevřený', 'closed' => 'Uzavřený']);
        $grid->addFilterText('search', '');
        $grid->setDefaultFilter(['state' => 'open']);

        return $grid;
    }

    /** @param array<string, mixed> $state */
    private function storage(array $state): IStateStorage
    {
        return new class($state) implements IStateStorage {
            /** @param array<string, mixed> $state */
            public function __construct(private array $state)
            {
            }

            public function loadState(string $key): mixed
            {
                return $this->state[$key] ?? null;
            }

            public function saveState(string $key, mixed $value): void
            {
                $this->state[$key] = $value;
            }

            public function deleteState(string $key): void
            {
                unset($this->state[$key]);
            }
        };
    }
}
