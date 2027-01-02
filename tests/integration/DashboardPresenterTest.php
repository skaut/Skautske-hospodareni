<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\BasePresenter;
use App\Components\Factories\Payment\ICreateButtonFactory;
use App\Components\Factories\Payment\IPairButtonFactory;
use App\Components\Payment\PairButton;
use App\DashboardPresenter;
use App\Model\Announcement\Entity\Announcement;
use App\Model\Announcement\Repository\AnnouncementRepository;
use App\Model\Common\Services\QueryBus;
use App\Model\DTO\Payment\Group;
use App\Model\Payment\ReadModel\Queries\GetGroupList;
use App\Model\Unit\UnitService;
use App\Model\User\UserService;
use IntegrationTest;
use Latte\Engine;
use Mockery;
use Nette\Application\UI\Control;
use Nette\Bridges\ApplicationLatte\DefaultTemplate;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Nette\Security\UserStorage;
use ReflectionProperty;

final class DashboardPresenterTest extends IntegrationTest
{
    /** @return string[] */
    protected function getTestedAggregateRoots(): array
    {
        return [Announcement::class];
    }

    /** @return array<string, array{array<int, string>, list<int>}> */
    public static function editableUnits(): array
    {
        return [
            'one of the readable units' => [[20 => 'Oddíl'], [2, 3]],
            'role with read access only' => [[], []],
        ];
    }

    /**
     * Pairing completes payments, so reading a group is not enough for it.
     *
     * @param array<int, string> $editableUnits
     * @param list<int>          $pairedGroupIds
     *
     * @dataProvider editableUnits
     */
    public function testPairingTakesOnlyGroupsTheUserMayEdit(array $editableUnits, array $pairedGroupIds): void
    {
        $pairButton = Mockery::mock(PairButton::class)->makePartial();
        $pairButton->shouldReceive('setGroups')->once()->with($pairedGroupIds);
        $pairButtons = Mockery::mock(IPairButtonFactory::class);
        $pairButtons->allows('create')->andReturn($pairButton);

        $units = Mockery::mock(UnitService::class);
        $units->allows('getReadUnits')->andReturn([10 => 'Středisko', 20 => 'Oddíl']);
        $units->allows('getUnits')->with(Mockery::type(User::class), UserService::ACCESS_EDIT)->andReturn($editableUnits);

        $groups = [$this->group(1, [10]), $this->group(2, [20]), $this->group(3, [10, 20])];
        $queryBus = Mockery::mock(QueryBus::class);
        $queryBus->allows('handle')->andReturnUsing(static fn (object $query): array => $query instanceof GetGroupList ? $groups : []);

        $presenter = new DashboardPresenter(
            $pairButtons,
            Mockery::mock(ICreateButtonFactory::class),
            new AnnouncementRepository($this->entityManager),
        );
        $userStorage = Mockery::mock(UserStorage::class);
        $userStorage->allows('getState')->andReturn([true, new SimpleIdentity(1), null]);
        $presenter->injectPrimary(new Request(new UrlScript('http://localhost/')), new Response(), user: new User($userStorage));
        (new ReflectionProperty(BasePresenter::class, 'queryBus'))->setValue($presenter, $queryBus);
        (new ReflectionProperty(BasePresenter::class, 'unitService'))->setValue($presenter, $units);
        $template = new DefaultTemplate(new Engine());
        (new ReflectionProperty(Control::class, 'template'))->setValue($presenter, $template);

        $presenter->actionDefault();

        // The number of groups still counts all the user can see.
        self::assertSame(3, $template->getParameters()['groupCount'] ?? null);
    }

    protected function _after(): void
    {
        Mockery::close();

        parent::_after();
    }

    /** @param int[] $unitIds */
    private function group(int $id, array $unitIds): Group
    {
        return new Group($id, null, $unitIds, null, 'Skupina', null, null, null, null, 'open', null, '', 159);
    }
}
