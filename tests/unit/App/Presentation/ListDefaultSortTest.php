<?php

declare(strict_types=1);

namespace App\Presentation;

use App\BasePresenter;
use App\Components\DataGrid;
use App\Components\Factories\Camps\IExportDialogFactory as ICampsExportDialogFactory;
use App\Components\Factories\Event\IExportDialogFactory as IEventsExportDialogFactory;
use App\Components\Factories\Payment\ICreateButtonFactory;
use App\Components\Factories\Payment\IPairButtonFactory;
use App\Components\Grids\DtoListDataSource;
use App\Components\Grids\GridFactory;
use App\Components\Payment\PaymentList;
use App\Model\Auth\IAuthorizator;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Payment\Payment as PaymentDto;
use App\Model\DTO\Travel\Command;
use App\Model\Payment\BankAccountService;
use App\Model\Payment\Mailing\PaymentEmailQueue;
use App\Model\Payment\Payment\State;
use App\Model\Payment\PaymentService;
use App\Model\Travel\Passenger;
use App\Model\Travel\TravelService;
use App\Presentation\Camps\Default\DefaultPresenter as CampsDefaultPresenter;
use App\Presentation\Events\Default\DefaultPresenter as EventsDefaultPresenter;
use App\Presentation\Payments\GroupList\GroupListPresenter;
use App\Presentation\Travel\Default\DefaultPresenter as TravelDefaultPresenter;
use Cake\Chronos\ChronosDate;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Mockery;
use Money\Money;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Nette\Security\UserStorage;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/** Lists show the newest record first unless the user chooses another sort. The email queue is final, so it is not mocked. */
final class ListDefaultSortTest extends Unit
{
    protected function _after(): void
    {
        Mockery::close();
    }

    public function testEventsGridSortsByStartDateNewestFirst(): void
    {
        $presenter = new EventsDefaultPresenter(Mockery::mock(IEventsExportDialogFactory::class), new GridFactory());
        $this->injectServices($presenter);

        $grid = $this->createGrid($presenter);

        self::assertSame(['startDate' => DataGrid::SORT_DESC], $grid->defaultSort);
    }

    public function testCampsGridSortsByStartDateNewestFirst(): void
    {
        $presenter = new CampsDefaultPresenter(new GridFactory(), Mockery::mock(ICampsExportDialogFactory::class));
        $this->injectServices($presenter);

        $grid = $this->createGrid($presenter);

        self::assertSame(['startDate' => DataGrid::SORT_DESC], $grid->defaultSort);
    }

    public function testPaymentsInOneStateListNewestFirst(): void
    {
        $model = Mockery::mock(PaymentService::class);
        $model->shouldReceive('getGroup')->andReturn(null);
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturn(null);

        $payments = [
            $this->payment(1, State::PREPARING),
            $this->payment(2, State::PREPARING),
            $this->payment(3, State::COMPLETED),
            $this->payment(4, State::PREPARING),
        ];
        $list = new PaymentList($model, (new ReflectionClass(PaymentEmailQueue::class))->newInstanceWithoutConstructor(), 1, true, $queryBus, new GridFactory());
        $list->setPayments($payments);
        $grid = (new ReflectionMethod($list, 'createComponentGrid'))->invoke($list);

        $sortByState = $grid->getColumn('state')->getSortableCallback();
        $sorted = $sortByState(new DtoListDataSource($payments), ['state' => DataGrid::SORT_ASC]);

        self::assertSame([4, 2, 1, 3], array_map(static fn (PaymentDto $payment): int => $payment->getId(), $sorted->getData()));
    }

    public function testTravelCommandsGridListsNewestFirst(): void
    {
        $grid = $this->createTravelGrid([
            $this->command(1, '2024-05-01'),
            $this->command(2, '2026-03-01'),
            $this->command(3, null),
            $this->command(4, '2025-09-01'),
        ]);

        self::assertSame([2, 4, 1, 3], $this->ids($grid->getFilteredAndSortedData()));
    }

    public function testTravelCommandsGridFiltersByYear(): void
    {
        $grid = $this->createTravelGrid([
            $this->command(1, '2025-01-10'),
            $this->command(2, '2026-03-01'),
            $this->command(3, null),
            $this->command(4, '2025-09-01'),
        ]);
        $grid->filter = ['year' => '2025'];

        self::assertSame([4, 1], $this->ids($grid->getFilteredAndSortedData()));
    }

    /** The year select sends "2025", but Nette turns a numeric option key into an int; a URL keeps it a string. */
    public function testTravelCommandsGridFiltersByYearChosenInSelect(): void
    {
        $commands = [
            $this->command(1, '2025-01-10'),
            $this->command(2, '2026-03-01'),
            $this->command(3, null),
        ];

        $grid = $this->createTravelGrid($commands);
        $grid->filter = ['year' => 2025];
        self::assertSame([1], $this->ids($grid->getFilteredAndSortedData()));

        $grid = $this->createTravelGrid($commands);
        $grid->filter = ['year' => 2023];
        self::assertSame([], $this->ids($grid->getFilteredAndSortedData()));
    }

    public function testPaymentGroupsGridFiltersByYear(): void
    {
        $grid = $this->createPaymentGroupsGrid();
        $grid->filter = ['year' => '2025'];

        self::assertSame([4, 1], array_values(array_map(static fn (array $row): int => $row['id'], $grid->getFilteredAndSortedData())));
    }

    public function testPaymentGroupsGridFiltersByYearChosenInSelect(): void
    {
        $grid = $this->createPaymentGroupsGrid();
        $grid->filter = ['year' => 2025];
        self::assertSame([4, 1], array_values(array_map(static fn (array $row): int => $row['id'], $grid->getFilteredAndSortedData())));

        $grid = $this->createPaymentGroupsGrid();
        $grid->filter = ['year' => 2023];
        self::assertSame([], $grid->getFilteredAndSortedData());
    }

    private function createPaymentGroupsGrid(): DataGrid
    {
        $presenter = new GroupListPresenter(
            new GridFactory(),
            Mockery::mock(IPairButtonFactory::class),
            Mockery::mock(ICreateButtonFactory::class),
            Mockery::mock(PaymentService::class),
            Mockery::mock(BankAccountService::class),
        );
        (new ReflectionProperty(GroupListPresenter::class, 'gridRows'))->setValue($presenter, [
            ['id' => 1, 'name' => 'A', 'units' => '', 'createdAt' => new DateTimeImmutable('2025-02-01')],
            ['id' => 2, 'name' => 'B', 'units' => '', 'createdAt' => new DateTimeImmutable('2026-02-01')],
            ['id' => 3, 'name' => 'C', 'units' => '', 'createdAt' => null],
            ['id' => 4, 'name' => 'D', 'units' => '', 'createdAt' => new DateTimeImmutable('2025-08-01')],
        ]);

        return $this->createGrid($presenter);
    }

    /** @param Command[] $commands */
    private function createTravelGrid(array $commands): DataGrid
    {
        $travelService = Mockery::mock(TravelService::class);
        $travelService->shouldReceive('getVisibleUserCommands')->andReturn($commands);
        $travelService->shouldReceive('findVehiclesByIds')->andReturn([]);

        $presenter = new TravelDefaultPresenter($travelService, new GridFactory());
        $storage = Mockery::mock(UserStorage::class);
        $storage->shouldReceive('getState')->andReturn([true, new SimpleIdentity(1, [], ['access' => []]), null]);
        $user = new User($storage);
        $presenter->injectPrimary(Mockery::mock(IRequest::class), Mockery::mock(IResponse::class), user: $user);

        return $this->createGrid($presenter);
    }

    /**
     * @param mixed[] $rows
     *
     * @return int[]
     */
    private function ids(array $rows): array
    {
        return array_values(array_map(static fn (Command $row): int => $row->getId(), $rows));
    }

    private function command(int $id, ?string $firstTravelDate): Command
    {
        return new Command(
            $id,
            1,
            null,
            new Passenger('Řidič', '', ''),
            'Cesta '.$id,
            '',
            '',
            Money::CZK(0),
            Money::CZK(0),
            '',
            null,
            Money::CZK(0),
            $firstTravelDate === null ? null : new DateTimeImmutable($firstTravelDate),
            Money::CZK(0),
            Money::CZK(0),
            Command::STATE_IN_PROGRESS,
            null,
            [],
            '',
        );
    }

    private function createGrid(BasePresenter $presenter): DataGrid
    {
        return (new ReflectionMethod($presenter, 'createComponentGrid'))->invoke($presenter);
    }

    private function injectServices(BasePresenter $presenter): void
    {
        $authorizator = Mockery::mock(IAuthorizator::class);
        $authorizator->shouldReceive('isAllowed')->andReturn(false);
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->shouldReceive('handle')->andReturn([]);

        (new ReflectionProperty(BasePresenter::class, 'authorizator'))->setValue($presenter, $authorizator);
        (new ReflectionProperty(BasePresenter::class, 'queryBus'))->setValue($presenter, $queryBus);
    }

    private function payment(int $id, string $state): PaymentDto
    {
        return new PaymentDto(
            $id,
            'Platba '.$id,
            Money::CZK(100),
            [],
            ChronosDate::today(),
            null,
            null,
            '',
            false,
            State::get($state),
            null,
            null,
            null,
            null,
            1,
            [],
        );
    }
}
