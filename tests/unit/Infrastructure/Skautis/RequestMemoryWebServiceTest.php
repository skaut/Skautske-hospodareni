<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Codeception\Test\Unit;
use LogicException;
use Mockery;
use Mockery\MockInterface;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceFactoryInterface;
use Skautis\Wsdl\WebServiceInterface;
use stdClass;

use function array_combine;
use function array_keys;
use function array_slice;
use function array_values;

final class RequestMemoryWebServiceTest extends Unit
{
    private const EVENTS = 'https://test-is.skaut.cz/JunakWebservice/Events.asmx?WSDL';
    private const ORGANIZATION = 'https://test-is.skaut.cz/JunakWebservice/OrganizationUnit.asmx?WSDL';

    public function testRepeatedReadAsksSkautisOnlyOnce(): void
    {
        $answer = [new stdClass()];
        $events = $this->skautisService();
        $events->shouldReceive('call')->once()->with('ParticipantGeneralAll', [['ID_EventGeneral' => 1]])->andReturn($answer);
        $service = $this->factory([self::EVENTS => $events])->createWebService(self::EVENTS, ['ID_Login' => 'a']);

        self::assertSame($answer, $service->__call('ParticipantGeneralAll', [['ID_EventGeneral' => 1]]));
        self::assertSame($answer, $service->__call('participantGeneralAll', [['ID_EventGeneral' => 1]]));
    }

    public function testReadWithOtherArgumentsIsNotAnsweredFromMemory(): void
    {
        $events = $this->skautisService();
        $events->shouldReceive('call')->once()->with('ParticipantCampAll', [['ID_EventCamp' => 1]])->andReturn(['all']);
        $events->shouldReceive('call')->once()->with('ParticipantCampAll', [['ID_EventCamp' => 1, 'Real' => true]])->andReturn(['real']);
        $service = $this->factory([self::EVENTS => $events])->createWebService(self::EVENTS, ['ID_Login' => 'a']);

        self::assertSame(['all'], $service->__call('ParticipantCampAll', [['ID_EventCamp' => 1]]));
        self::assertSame(['real'], $service->__call('ParticipantCampAll', [['ID_EventCamp' => 1, 'Real' => true]]));
    }

    public function testReadOfAnotherLoginIsNotAnsweredFromMemory(): void
    {
        $organization = $this->skautisService();
        $organization->shouldReceive('call')->twice()->andReturn('first login', 'second login');
        $factory = $this->factory([self::ORGANIZATION => $organization]);

        self::assertSame('first login', $factory->createWebService(self::ORGANIZATION, ['ID_Login' => 'a'])->call('UnitDetail', [['ID' => 1]]));
        self::assertSame('second login', $factory->createWebService(self::ORGANIZATION, ['ID_Login' => 'b'])->call('UnitDetail', [['ID' => 1]]));
    }

    /** @return array<string, array{string}> */
    public function getChanges(): array
    {
        return [
            'insert' => ['ParticipantGeneralInsert'],
            'update' => ['PersonUpdateBasic'],
            'delete' => ['ParticipantGeneralDelete'],
            'role change' => ['LoginUpdate'],
            'unknown function' => ['EventGeneralCopy'],
        ];
    }

    /**
     * A change of a person in OrganizationUnit must be visible in the participants from Events.
     *
     * @dataProvider getChanges
     */
    public function testChangeInAnyServiceDropsRememberedReads(string $change): void
    {
        $events = $this->skautisService();
        $events->shouldReceive('call')->twice()->with('ParticipantGeneralAll', [])->andReturn('before', 'after');
        $organization = $this->skautisService();
        $organization->shouldReceive('call')->twice()->with($change, [])->andReturn(new stdClass());
        $factory = $this->factory([self::EVENTS => $events, self::ORGANIZATION => $organization]);
        $eventService = $factory->createWebService(self::EVENTS, ['ID_Login' => 'a']);
        $organizationService = $factory->createWebService(self::ORGANIZATION, ['ID_Login' => 'a']);

        self::assertSame('before', $eventService->call('ParticipantGeneralAll'));
        $organizationService->call($change);
        $organizationService->call($change);
        self::assertSame('after', $eventService->call('ParticipantGeneralAll'));
    }

    public function testFailedReadIsNotRemembered(): void
    {
        $organization = $this->skautisService();
        $attempt = 0;
        $organization->shouldReceive('call')->twice()->andReturnUsing(static function () use (&$attempt): string {
            return ++$attempt === 1 ? throw new PermissionException('Nemáte oprávnění') : 'result';
        });
        $service = $this->factory([self::ORGANIZATION => $organization])->createWebService(self::ORGANIZATION, []);

        try {
            $service->call('PersonDetail', [['ID' => 1]]);
            self::fail('The error of skautIS must reach the caller.');
        } catch (PermissionException) {
        }

        self::assertSame('result', $service->call('PersonDetail', [['ID' => 1]]));
    }

    public function testPreloadedReadsAreAnsweredFromMemory(): void
    {
        $denied = new PermissionException('Nemáte oprávnění');
        $organization = $this->parallelSkautisService();
        $organization->shouldReceive('call')->once()->with('PersonDetail', [['ID' => 1]])->andReturn('first');
        $organization->shouldReceive('callAll')
            ->once()
            ->withArgs(static fn (string $name, array $calls): bool => $name === 'PersonDetail'
                && array_values($calls) === [[['ID' => 2]], [['ID' => 3]], [['ID' => 4]]])
            ->andReturnUsing(static fn (string $_name, array $calls): array => array_combine(
                array_slice(array_keys($calls), 0, 2),
                ['second', $denied],
            ));
        // The fourth person was not loaded, so the ordinary call asks for them again.
        $organization->shouldReceive('call')->once()->with('PersonDetail', [['ID' => 4]])->andReturn('fourth');
        $service = $this->factory([self::ORGANIZATION => $organization])->createWebService(self::ORGANIZATION, []);

        self::assertSame('first', $service->__call('PersonDetail', [['ID' => 1]]));
        $service->preload('PersonDetail', [['ID' => 1], ['ID' => 2], ['ID' => 3], ['ID' => 4]]);

        self::assertSame('second', $service->__call('PersonDetail', [['ID' => 2]]));
        self::assertSame('fourth', $service->__call('PersonDetail', [['ID' => 4]]));

        $this->expectExceptionObject($denied);
        $service->__call('PersonDetail', [['ID' => 3]]);
    }

    public function testSingleReadIsNotPreloaded(): void
    {
        $organization = $this->parallelSkautisService();
        $organization->shouldNotReceive('callAll');
        $organization->shouldReceive('call')->once()->andReturn('answer');
        $service = $this->factory([self::ORGANIZATION => $organization])->createWebService(self::ORGANIZATION, []);

        $service->preload('PersonDetail', [['ID' => 1]]);

        self::assertSame('answer', $service->__call('PersonDetail', [['ID' => 1]]));
    }

    public function testChangesCannotBePreloaded(): void
    {
        $organization = $this->parallelSkautisService();
        $organization->shouldNotReceive('callAll');
        $service = $this->factory([self::ORGANIZATION => $organization])->createWebService(self::ORGANIZATION, []);

        $this->expectException(LogicException::class);
        $service->preload('PersonUpdateBasic', [['ID' => 1], ['ID' => 2]]);
    }

    public function testListenersAreRegisteredAtSkautisService(): void
    {
        $listener = static function (): void {
        };
        $events = $this->skautisService();
        $events->shouldReceive('subscribe')->once()->with('1', $listener);

        $this->factory([self::EVENTS => $events])->createWebService(self::EVENTS, [])->subscribe('1', $listener);
    }

    protected function _after(): void
    {
        Mockery::close();
    }

    private function skautisService(): WebServiceInterface&MockInterface
    {
        return Mockery::mock(WebServiceInterface::class);
    }

    private function parallelSkautisService(): WebServiceInterface&ParallelCalls&MockInterface
    {
        return Mockery::mock(WebServiceInterface::class, ParallelCalls::class);
    }

    /** @param array<string, WebServiceInterface> $services by URL */
    private function factory(array $services): RequestMemoryWebServiceFactory
    {
        $inner = Mockery::mock(WebServiceFactoryInterface::class);
        $inner->shouldReceive('createWebService')->andReturnUsing(static fn (string $url): WebServiceInterface => $services[$url]);

        return new RequestMemoryWebServiceFactory($inner);
    }
}
