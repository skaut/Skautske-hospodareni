<?php

declare(strict_types=1);

namespace App\Model\User;

use App\Model\Common\Services\QueryBus;
use Codeception\Test\Unit;
use Mockery;
use Mockery\MockInterface;
use Skautis\SessionAdapter\FakeAdapter;
use Skautis\Skautis;
use Skautis\User;
use Skautis\Wsdl\WebServiceInterface;
use Skautis\Wsdl\WsdlException;
use Skautis\Wsdl\WsdlManager;

final class UserServiceTest extends Unit
{
    /** A forward to another presenter runs the startup again within one request. */
    public function testLoginIsExtendedOnlyOncePerRequest(): void
    {
        $userManagement = $this->userManagement();
        $userManagement->shouldReceive('LoginUpdateRefresh')->once()->andReturn($this->extendedLogin());
        $service = $this->createService($userManagement);

        $service->updateLogoutTime();
        $service->updateLogoutTime();

        self::assertSame('2030-01-01 10:00:00', $service->getUser()->getLogoutDate()->format('Y-m-d H:i:s'));
    }

    public function testLoginIsExtendedAgainAfterRoleChange(): void
    {
        $userManagement = $this->userManagement();
        $userManagement->shouldReceive('LoginUpdateRefresh')->twice()->andReturn($this->extendedLogin());
        $userManagement->shouldReceive('LoginUpdate')->once()->andReturn((object) ['ID_Unit' => 5]);
        $service = $this->createService($userManagement);

        $service->updateLogoutTime();
        $service->updateSkautISRole(3);
        $service->updateLogoutTime();

        self::assertSame(3, $service->getRoleId());
    }

    public function testFailedExtensionIsTriedAgain(): void
    {
        $userManagement = $this->userManagement();
        $attempt = 0;
        $userManagement->shouldReceive('LoginUpdateRefresh')->twice()->andReturnUsing(function () use (&$attempt): object {
            return ++$attempt === 1 ? throw new WsdlException('Could not connect to host') : $this->extendedLogin();
        });
        $service = $this->createService($userManagement);

        try {
            $service->updateLogoutTime();
            self::fail('The error of skautIS must reach the caller.');
        } catch (WsdlException) {
        }

        $service->updateLogoutTime();

        self::assertNotNull($service->getUser()->getLogoutDate());
    }

    protected function _after(): void
    {
        Mockery::close();
    }

    private function userManagement(): WebServiceInterface&MockInterface
    {
        return Mockery::mock(WebServiceInterface::class);
    }

    private function extendedLogin(): object
    {
        return (object) ['DateLogout' => '2030-01-01T10:00:00.123'];
    }

    private function createService(WebServiceInterface $userManagement): UserService
    {
        $wsdlManager = Mockery::mock(WsdlManager::class);
        $wsdlManager->shouldReceive('getWebService')->andReturn($userManagement);
        $user = new User($wsdlManager, new FakeAdapter());
        $user->setLoginData('login', 1, 2);

        return new UserService(new Skautis($wsdlManager, $user), Mockery::mock(QueryBus::class));
    }
}
