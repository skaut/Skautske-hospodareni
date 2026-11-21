<?php

declare(strict_types=1);

namespace App\Presentation\Travel\Default;

use App\Components\Grids\GridFactory;
use App\Model\Travel\TravelService;
use Codeception\Test\Unit;
use Contributte\Datagrid\Datagrid;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use ReflectionClass;
use ReflectionMethod;
use ReflectionObject;
use ReflectionProperty;

final class DefaultPresenterGridTest extends Unit
{
    /** Without remember state, the command grid forgets its filters when the user returns to it. */
    public function testCommandGridRemembersFiltersInSession(): void
    {
        $presenter = new DefaultPresenter($this->createStub(TravelService::class), new GridFactory());
        $this->signIn($presenter);

        $grid = (new ReflectionMethod($presenter, 'createComponentGrid'))->invoke($presenter);

        self::assertInstanceOf(Datagrid::class, $grid);
        $remember = new ReflectionProperty($grid, 'rememberState');
        self::assertTrue($remember->getValue($grid));
    }

    private function signIn(DefaultPresenter $presenter): void
    {
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $this->setProperty($user, 'authenticated', true);
        $this->setProperty($user, 'identity', new SimpleIdentity(1, null, ['access' => []]));
        $presenter->injectPrimary(
            $this->createStub(IRequest::class),
            $this->createStub(IResponse::class),
            user: $user,
        );
    }

    private function setProperty(object $object, string $name, mixed $value): void
    {
        $property = (new ReflectionObject($object))->getProperty($name);
        $property->setValue($object, $value);
    }
}
