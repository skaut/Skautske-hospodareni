<?php

declare(strict_types=1);

namespace App\Model\Infrastructure\Skautis;

use Codeception\Test\Unit;
use Mockery;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Skautis\Wsdl\PermissionException;
use Skautis\Wsdl\WebServiceFactoryInterface;
use Skautis\Wsdl\WebServiceInterface;
use Skautis\Wsdl\WsdlException;
use SoapFault;

use function array_map;

final class RetryingWebServiceTest extends Unit
{
    private TestHandler $log;

    protected function _before(): void
    {
        $this->log = new TestHandler();
    }

    public function testRetryableWsdlExceptionIsRetried(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $attempt = 0;
        $inner->shouldReceive('call')
            ->twice()
            ->withArgs(['eventGeneralAll', []])
            ->andReturnUsing(static function () use (&$attempt): string {
                ++$attempt;

                if ($attempt === 1) {
                    throw new WsdlException('Could not connect to host');
                }

                return 'result';
            });

        self::assertSame('result', $this->createService($inner)->call('eventGeneralAll'));

        $records = $this->log->getRecords();
        self::assertCount(1, $records);
        self::assertSame('Skautis did not answer a call.', $records[0]->message);
        self::assertSame('eventGeneralAll', $records[0]->context['function']);
        self::assertSame('Could not connect to host', $records[0]->context['error']);
        self::assertTrue($records[0]->context['repeated']);
    }

    public function testLostResponseOfReadIsRetried(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $attempt = 0;
        $inner->shouldReceive('call')
            ->twice()
            ->withArgs(['UnitDetail', []])
            ->andReturnUsing(static function () use (&$attempt): string {
                ++$attempt;

                if ($attempt === 1) {
                    throw self::lostResponse();
                }

                return 'result';
            });

        self::assertSame('result', $this->createService($inner)->call('UnitDetail'));
    }

    public function testLostResponseOfInsertIsNotRetried(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $inner->shouldReceive('call')
            ->once()
            ->andThrow(self::lostResponse());

        $this->expectException(WsdlException::class);
        $this->expectExceptionMessage('Error Fetching http headers');

        $this->createService($inner)->call('ParticipantGeneralInsert');
    }

    public function testNonRetryableWsdlExceptionIsNotRetried(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $inner->shouldReceive('call')
            ->once()
            ->andThrow(new WsdlException('Server was unable to process request.'));

        $this->expectException(WsdlException::class);
        $this->expectExceptionMessage('Server was unable to process request.');

        $this->createService($inner)->call('eventGeneralAll');
    }

    public function testPermissionExceptionIsNotRetried(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $inner->shouldReceive('call')
            ->once()
            ->andThrow(new PermissionException('Nemáte oprávnění.'));

        $this->expectException(PermissionException::class);

        $this->createService($inner)->call('eventGeneralAll');
    }

    /** A refused call says nothing about the next one. */
    public function testRefusalDoesNotCountAsOutage(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class);
        $inner->shouldReceive('call')
            ->with('UnitDetail', [])
            ->andThrow(new WsdlException('Server was unable to process request.'));
        $inner->shouldReceive('call')
            ->with('UserDetail', [])
            ->andReturn('user');
        $service = $this->createService($inner);

        self::assertInstanceOf(WsdlException::class, $this->catchFailure($service, 'UnitDetail'));
        self::assertSame('user', $service->call('UserDetail'));
    }

    /** The request must end: after the last attempt no service asks skautIS again. */
    public function testNoServiceCallsSkautisAfterAnOutage(): void
    {
        $organization = Mockery::mock(WebServiceInterface::class, ParallelCalls::class);
        $organization->shouldReceive('call')
            ->times(3)
            ->andThrow(new WsdlException('Could not connect to host'));
        $organization->shouldNotReceive('callAll');
        $event = Mockery::mock(WebServiceInterface::class);
        $event->shouldNotReceive('call');

        $factory = $this->createFactory($organization, $event);
        $organizationService = $factory->createWebService('organization', []);
        $eventService = $factory->createWebService('event', []);

        $failure = $this->catchFailure($organizationService, 'UnitDetail');

        self::assertInstanceOf(WsdlException::class, $failure);
        self::assertSame($failure, $this->catchFailure($organizationService, 'UnitDetail'));
        self::assertSame($failure, $this->catchFailure($eventService, 'EventGeneralAll'));
        self::assertSame([], $organizationService->callAll('PersonContactAll', ['a' => []]));
        self::assertSame(
            [true, true, false],
            array_map(static fn ($record) => $record->context['repeated'], $this->log->getRecords()),
        );
    }

    public function testRetriesAreLimitedForTheWholeRequest(): void
    {
        $outage = new SkautisOutage();

        for ($retry = 1; $retry <= 4; ++$retry) {
            self::assertTrue($outage->allowsRetryAfter(0.1));
        }

        self::assertFalse($outage->allowsRetryAfter(0.1));
    }

    public function testSlowOutageIsNotRepeatedForLong(): void
    {
        $outage = new SkautisOutage();

        self::assertTrue($outage->allowsRetryAfter(6.0));
        self::assertFalse($outage->allowsRetryAfter(6.0));
    }

    public function testParallelCallsArePassedOn(): void
    {
        $inner = Mockery::mock(WebServiceInterface::class, ParallelCalls::class);
        $inner->shouldReceive('callAll')
            ->once()
            ->with('PersonContactAll', ['a' => ['ID_Person' => 1]])
            ->andReturn(['a' => 'contacts']);

        self::assertSame(
            ['a' => 'contacts'],
            $this->createService($inner)->callAll('PersonContactAll', ['a' => ['ID_Person' => 1]]),
        );
    }

    private function createService(WebServiceInterface $inner): RetryingWebService
    {
        return $this->createFactory($inner)->createWebService('service', []);
    }

    private function createFactory(WebServiceInterface ...$services): RetryingWebServiceFactory
    {
        $inner = Mockery::mock(WebServiceFactoryInterface::class);
        $inner->shouldReceive('createWebService')->andReturnValues($services);

        return new RetryingWebServiceFactory($inner, new Logger('test', [$this->log]));
    }

    private function catchFailure(RetryingWebService $service, string $functionName): ?WsdlException
    {
        try {
            $service->call($functionName);
        } catch (WsdlException $exception) {
            return $exception;
        }

        return null;
    }

    /** The exception skautis/skautis throws when skautIS does not answer: the SoapFault message without its "HTTP" fault code. */
    private static function lostResponse(): WsdlException
    {
        return new WsdlException('Error Fetching http headers', 0, new SoapFault('HTTP', 'Error Fetching http headers'));
    }
}
